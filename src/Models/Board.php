<?php

namespace Statikbe\FilamentVoight\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Resources\Components\ProjectPackageOperator;
use Statikbe\FilamentVoight\Support\BoardCriteria;

/**
 * An upgrade board: one card per project, visible to every panel user and moved from to do to done by the owner and the members.
 *
 * @phpstan-import-type Criteria from BoardCriteria
 *
 * @property string $id
 * @property string $name
 * @property int $created_by
 * @property Criteria|null $criteria The package filter or vulnerability the board was made from; null when it cannot be re-checked.
 * @property list<array{id: string, name: string, removed: bool}>|null $custom_columns In display order; removed ones are kept to name them in the card history.
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Board extends Model
{
    use HasFactory;
    use HasUlids;

    protected $table = 'voight_boards';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'custom_columns' => 'array',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(FilamentVoight::config()->getUserModel(), 'created_by');
    }

    /**
     * The users who may move cards besides the owner; the owner is not one of them.
     *
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        /** @var class-string<User> $userModel */
        $userModel = FilamentVoight::config()->getUserModel();

        return $this->belongsToMany($userModel, 'voight_board_user', 'board_id', 'user_id');
    }

    /**
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(FilamentVoight::config()->getProjectModel(), 'voight_board_project', 'board_id', 'project_id')
            ->withPivot('column', 'position');
    }

    /**
     * The history of the cards, newest first.
     *
     * @return HasMany<BoardCardMove, $this>
     */
    public function cardMoves(): HasMany
    {
        return $this->hasMany(FilamentVoight::config()->getBoardCardMoveModel(), 'board_id')->latest()->latest('id');
    }

    /**
     * The comments on all cards, oldest first.
     *
     * @return HasMany<BoardCardComment, $this>
     */
    public function cardComments(): HasMany
    {
        return $this->hasMany(FilamentVoight::config()->getBoardCardCommentModel(), 'board_id')->oldest()->oldest('id');
    }

    public function isOwnedBy(?Authenticatable $user): bool
    {
        return $user !== null && (string) $this->created_by === (string) $user->getAuthIdentifier();
    }

    /**
     * Everyone can view a board; only the owner and the members move its cards. There is no admin exception.
     */
    public function canMoveCards(?Authenticatable $user): bool
    {
        return $this->isOwnedBy($user) || ($user !== null && $this->members()->whereKey($user->getAuthIdentifier())->exists());
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * The columns the owner added and did not remove.
     *
     * @return list<array{id: string, name: string, removed: bool}>
     */
    public function customColumns(): array
    {
        return array_values(array_filter($this->custom_columns ?? [], fn (array $column): bool => ! $column['removed']));
    }

    /**
     * The columns of the board in display order, label per value of the card's `column`.
     *
     * @return array<string, string>
     */
    public function columns(): array
    {
        return [
            BoardColumn::ToDo->value => BoardColumn::ToDo->label(),
            BoardColumn::InProgress->value => BoardColumn::InProgress->label(),
            ...array_column($this->customColumns(), 'name', 'id'),
            BoardColumn::Done->value => BoardColumn::Done->label(),
        ];
    }

    /**
     * Also names removed columns, for the card history.
     */
    public function columnLabel(string $column): string
    {
        return BoardColumn::tryFrom($column)?->label() ?? array_column($this->custom_columns ?? [], 'name', 'id')[$column] ?? $column;
    }

    public function criteriaSummary(): ?string
    {
        return isset($this->criteria['vulnerability_id'])
            ? $this->criteriaVulnerability()?->source_id
            : $this->criteriaOperator()?->getSummary();
    }

    /**
     * The packages the board tracks: those of the criteria, or those the vulnerability's advisory covers.
     *
     * @return list<string>
     */
    public function packageIds(): array
    {
        if (! isset($this->criteria['vulnerability_id'])) {
            return $this->criteria['package_id'] ?? [];
        }

        return array_values($this->criteriaVulnerability()?->vulnerablePackageRanges()->distinct()->pluck('package_id')->all() ?? []);
    }

    /**
     * Ids of the board's projects that still match the criteria in any environment; null without criteria.
     *
     * @return list<int>|null
     */
    public function affectedProjectIds(): ?array
    {
        if (isset($this->criteria['vulnerability_id'])) {
            // A removed vulnerability cannot be re-checked, which is not the same as fixed.
            $affected = $this->criteriaVulnerability()?->affectedProjects()
                ->whereIn('id', $this->projects()->select('voight_projects.id'));

            return $affected ? array_values($affected->pluck('id')->all()) : null;
        }

        $operator = $this->criteriaOperator();

        if ($operator === null) {
            return null;
        }

        $projects = FilamentVoight::config()->getProjectModel()::query()
            ->whereIn('id', $this->projects()->select('voight_projects.id'));

        return array_values($operator->apply($projects, 'id')->pluck('id')->all());
    }

    /**
     * Ids of the installs on the board's projects that still match the criteria; null when single installs cannot be judged.
     *
     * @return list<int|string>|null
     */
    public function affectedInstallIds(): ?array
    {
        if (isset($this->criteria['vulnerability_id'])) {
            return $this->vulnerableInstallIds();
        }

        $installs = $this->criteriaOperator()?->matchingInstalls();

        if ($installs === null) {
            return null;
        }

        return array_values($installs->whereIn('environment_id', $this->environmentIds())->pluck('id')->all());
    }

    /**
     * Installs with a current finding of the criteria's vulnerability; null when that no longer exists.
     *
     * @return list<int|string>|null
     */
    private function vulnerableInstallIds(): ?array
    {
        $vulnerability = $this->criteriaVulnerability();

        if ($vulnerability === null) {
            return null;
        }

        $findings = AuditFinding::constrainToCurrent(AuditFinding::query())
            ->where('vulnerability_id', $vulnerability->id)
            ->with('auditRun:id,environment_id')
            ->get()
            ->mapWithKeys(fn (AuditFinding $finding): array => ["{$finding->auditRun->environment_id}|{$finding->package_id}|{$finding->installed_version}" => true]);

        return array_values(FilamentVoight::config()->getEnvironmentPackageModel()::query()
            ->whereIn('environment_id', $this->environmentIds())
            ->whereIn('package_id', $this->packageIds())
            ->get()
            ->filter(fn (EnvironmentPackage $installed): bool => $findings->has("{$installed->environment_id}|{$installed->package_id}|{$installed->version}"))
            ->modelKeys());
    }

    /**
     * @return Builder<Environment>
     */
    private function environmentIds(): Builder
    {
        return FilamentVoight::config()->getEnvironmentModel()::query()
            ->select('id')
            ->whereIn('project_id', $this->projects()->select('voight_projects.id'));
    }

    private function criteriaVulnerability(): ?Vulnerability
    {
        $id = $this->criteria['vulnerability_id'] ?? null;

        return $id === null ? null : Vulnerability::query()->find($id);
    }

    private function criteriaOperator(): ?ProjectPackageOperator
    {
        if ($this->criteria === null || isset($this->criteria['vulnerability_id'])) {
            return null;
        }

        return ProjectPackageOperator::make('installed')->settings($this->criteria)->inverse(false);
    }
}
