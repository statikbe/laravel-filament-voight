<?php

namespace Statikbe\FilamentVoight\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Support\BoardCriteria;

/**
 * Writes upgrade boards: creating, sharing and moving cards.
 *
 * @phpstan-import-type Criteria from BoardCriteria
 */
class BoardService
{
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
     * Moves a card to a place in a column. Returns false when the board is archived.
     *
     * @param  int  $index  Place among the other cards of the target column, from 0.
     */
    public function moveCard(Board $board, int $projectId, BoardColumn $column, int $index): bool
    {
        return DB::transaction(function () use ($board, $projectId, $column, $index): bool {
            // Locks the board, so two people moving cards at once cannot end up with the same position.
            $board = $board->newQuery()->whereKey($board->getKey())->lockForUpdate()->firstOrFail();

            if ($board->isArchived()) {
                return false;
            }

            $board->projects()->findOrFail($projectId);

            $others = DB::table('voight_board_project')
                ->where('board_id', $board->getKey())
                ->where('column', $column->value)
                ->where('project_id', '!=', $projectId);

            $position = (clone $others)->orderBy('position')->offset(max(0, $index))->limit(1)->value('position');

            if ($position === null) {
                $last = $others->max('position');
                $position = $last === null ? 0 : $last + 1;
            } else {
                $others->where('position', '>=', $position)->increment('position');
            }

            $board->projects()->updateExistingPivot($projectId, ['column' => $column, 'position' => $position]);

            return true;
        });
    }
}
