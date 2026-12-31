<?php

namespace Statikbe\FilamentVoight\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Enums\EnvironmentStage;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Models\Environment;
use Statikbe\FilamentVoight\Models\EnvironmentVulnerability;
use Statikbe\FilamentVoight\Support\BoardCriteria;

/**
 * Writes upgrade boards: creating, sharing and moving cards.
 *
 * @phpstan-import-type Criteria from BoardCriteria
 */
class BoardService
{
    public function __construct(private EnvironmentVulnerabilityTracker $tracker) {}

    /**
     * @param  array<int, int|string>  $projectIds  Every project becomes a card in "to do", ordered by name.
     * @param  array<int, int|string>  $memberIds
     * @param  Criteria|null  $criteria
     */
    public function create(Authenticatable $owner, string $name, array $projectIds, array $memberIds = [], ?array $criteria = null): Board
    {
        return DB::transaction(function () use ($owner, $name, $projectIds, $memberIds, $criteria): Board {
            $board = FilamentVoight::config()->getBoardModel()::query()->create([
                'name' => $name,
                'created_by' => $owner->getAuthIdentifier(),
                'criteria' => $criteria,
            ]);

            $board->projects()->attach(
                FilamentVoight::config()->getProjectModel()::query()
                    ->whereKey($projectIds)
                    ->orderBy('name')
                    ->pluck('id')
                    ->mapWithKeys(fn (int $id, int $position): array => [$id => ['column' => BoardColumn::ToDo, 'position' => $position]])
                    ->all(),
            );
            $board->members()->attach($memberIds);

            return $board;
        });
    }

    /**
     * @param  array<int, int|string>  $memberIds
     */
    public function update(Board $board, string $name, array $memberIds): void
    {
        DB::transaction(function () use ($board, $name, $memberIds): void {
            $board->update(['name' => $name]);
            $board->members()->sync($memberIds);
        });
    }

    /**
     * Replaces the custom columns. Cards in a removed column go to "in progress".
     *
     * @param  array<int, array{id?: string|null, name: string}>  $columns  In display order; an unknown id is a new column.
     */
    public function saveColumns(Board $board, array $columns, Authenticatable $user): void
    {
        DB::transaction(function () use ($board, $columns, $user): void {
            $locked = $this->lock($board);

            if ($locked->isArchived()) {
                return;
            }

            $existing = collect($locked->custom_columns)->keyBy('id');
            $kept = collect($columns)->map(fn (array $column): array => [
                'id' => $existing->has($column['id'] ?? '') ? $column['id'] : (string) Str::ulid(),
                'name' => $column['name'],
                'removed' => false,
            ])->unique('id');
            $removed = $existing->except($kept->pluck('id')->all())->values();

            $cards = $locked->projects()
                ->wherePivotIn('column', $removed->pluck('id')->all())
                ->orderByPivot('position')
                ->get();

            foreach ($cards as $card) {
                $this->placeCard($locked, $card->id, BoardColumn::InProgress->value, PHP_INT_MAX, ['user_id' => $user->getAuthIdentifier()]);
            }

            $board->update([
                'custom_columns' => [...$kept->values()->all(), ...$removed->map(fn (array $column): array => [...$column, 'removed' => true])->all()],
            ]);
        });
    }

    /**
     * Moves a card to a place in a column. Returns false when the board is archived or has no such column.
     *
     * @param  int  $index  Place among the other cards of the target column, from 0.
     */
    public function moveCard(Board $board, int $projectId, string $column, int $index, Authenticatable $user): bool
    {
        return DB::transaction(function () use ($board, $projectId, $column, $index, $user): bool {
            $board = $this->lock($board);

            if ($board->isArchived() || ! isset($board->columns()[$column])) {
                return false;
            }

            $this->placeCard($board, $projectId, $column, $index, ['user_id' => $user->getAuthIdentifier()]);

            return true;
        });
    }

    /**
     * Moves the cards of the environment's project on every board of these vulnerabilities, to where the
     * vulnerability's history says they belong. Boards made from a package filter only move by hand.
     *
     * @param  array<int, string>  $vulnerabilityIds
     */
    public function moveCardsAutomatically(string $environmentId, array $vulnerabilityIds, string $auditRunId): void
    {
        $environment = FilamentVoight::config()->getEnvironmentModel()::query()->find($environmentId);

        if ($environment === null) {
            return;
        }

        $boards = FilamentVoight::config()->getBoardModel()::query()
            ->whereNull('archived_at')
            ->whereIn('criteria->vulnerability_id', $vulnerabilityIds)
            ->whereHas('projects', fn (Builder $projects): Builder => $projects->whereKey($environment->project_id))
            ->get();

        foreach ($boards as $board) {
            DB::transaction(function () use ($board, $environment, $auditRunId): void {
                $board = $this->lock($board);
                $card = $board->projects()->find($environment->project_id);
                $vulnerabilityId = $board->criteria['vulnerability_id'] ?? null;

                if ($board->isArchived() || $card === null || $vulnerabilityId === null) {
                    return;
                }

                $current = $card->getRelationValue('pivot')->column;
                $target = $this->automaticColumn($environment, $vulnerabilityId, $current);
                // A custom column is a kind of "in progress".
                $staysInCustomColumn = $target === BoardColumn::InProgress->value && BoardColumn::tryFrom($current) === null;

                if ($target !== $current && ! $staysInCustomColumn) {
                    // At the end of the column.
                    $this->placeCard($board, $environment->project_id, $target, PHP_INT_MAX, [
                        'is_automatic' => true,
                        'audit_run_id' => FilamentVoight::config()->getAuditRunModel()::query()->whereKey($auditRunId)->value('id'),
                    ]);
                }
            });
        }
    }

    /**
     * The column a card belongs in now that the vulnerability was fixed or came back in the environment.
     */
    private function automaticColumn(Environment $changed, string $vulnerabilityId, string $current): string
    {
        $isProduction = fn (Environment $environment): bool => EnvironmentStage::fromName($environment->name) === EnvironmentStage::Production;

        $production = FilamentVoight::config()->getEnvironmentModel()::query()
            ->where('project_id', $changed->project_id)
            ->get()
            ->filter($isProduction);

        $history = FilamentVoight::config()->getEnvironmentVulnerabilityModel()::query()
            ->where('vulnerability_id', $vulnerabilityId)
            ->whereHas('environment', fn (Builder $environment): Builder => $environment->where('project_id', $changed->project_id))
            ->get()
            ->keyBy('environment_id');

        $row = $history->get($changed->id);

        if ($row === null) {
            return $current;
        }

        if ($row->isOpen()) {
            // Only a finding in production undoes "done".
            if ($current !== BoardColumn::Done->value || ! $isProduction($changed)) {
                return $current;
            }

            return $history->contains(fn (EnvironmentVulnerability $row): bool => ! $row->isOpen()) ? BoardColumn::InProgress->value : BoardColumn::ToDo->value;
        }

        $isBlockingDone = fn (Environment $environment): bool => $history->get($environment->id)?->isOpen()
            ?? ! $this->tracker->isKnownClean($environment, $vulnerabilityId);

        return $production->isNotEmpty() && ! $production->contains($isBlockingDone) ? BoardColumn::Done->value : BoardColumn::InProgress->value;
    }

    /**
     * Locks the board, so two moves at once cannot end up with the same position.
     */
    private function lock(Board $board): Board
    {
        return $board->newQuery()->whereKey($board->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  Board  $board  Locked by the caller.
     * @param  array{user_id?: int|string, is_automatic?: bool, audit_run_id?: string|null}  $movedBy
     */
    private function placeCard(Board $board, int $projectId, string $column, int $index, array $movedBy): void
    {
        $previous = $board->projects()->findOrFail($projectId)->getRelationValue('pivot')->column;

        $others = DB::table('voight_board_project')
            ->where('board_id', $board->getKey())
            ->where('column', $column)
            ->where('project_id', '!=', $projectId);

        $position = (clone $others)->orderBy('position')->offset(max(0, $index))->limit(1)->value('position');

        if ($position === null) {
            $last = $others->max('position');
            $position = $last === null ? 0 : $last + 1;
        } else {
            $others->where('position', '>=', $position)->increment('position');
        }

        $board->projects()->updateExistingPivot($projectId, ['column' => $column, 'position' => $position]);

        if ($previous !== $column) {
            $board->cardMoves()->create([
                'project_id' => $projectId,
                'from_column' => $previous,
                'to_column' => $column,
                ...$movedBy,
            ]);
        }
    }
}
