<?php

namespace Statikbe\FilamentVoight\Resources\Components;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Statikbe\FilamentVoight\Enums\VoightIcon;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Resources\BoardResource;
use Statikbe\FilamentVoight\Resources\PackageResource\RelationManagers\InstallationsRelationManager;
use Statikbe\FilamentVoight\Services\BoardService;
use Statikbe\FilamentVoight\Support\BoardCriteria;

/**
 * Creates an upgrade board from a filtered table or a vulnerability and opens it.
 *
 * @phpstan-import-type Criteria from BoardCriteria
 */
class CreateBoardAction
{
    private const string NAME = 'createBoard';

    /**
     * Header action: every project in the filtered installations of a package.
     */
    public static function forInstallations(): Action
    {
        return self::configure(Action::make(self::NAME))
            ->modalDescription(voightTrans('models.board.actions.create_from_installations_description'))
            ->disabled(fn (HasTable $livewire): bool => $livewire->getAllTableRecordsCount() === 0)
            ->action(function (Action $action, InstallationsRelationManager $livewire, array $data): void {
                $projectIds = FilamentVoight::config()->getEnvironmentModel()::query()
                    ->whereIn('id', $livewire->getFilteredTableQuery()->reorder()->select('environment_id'))
                    ->distinct()
                    ->pluck('project_id')
                    ->all();

                self::create($action, $data, $projectIds, BoardCriteria::fromInstallationFilters(
                    $livewire->getOwnerRecord()->getKey(),
                    $livewire->getTableFilterState('queryBuilder'),
                ));
            });
    }

    /**
     * Bulk action: the selected projects.
     */
    public static function forProjects(): BulkAction
    {
        return self::configure(BulkAction::make(self::NAME))
            ->modalDescription(voightTrans('models.board.actions.create_from_projects_description'))
            ->action(
                /** @param Collection<int, Project> $records */
                fn (BulkAction $action, HasTable $livewire, Collection $records, array $data) => self::create(
                    $action,
                    $data,
                    $records->modelKeys(),
                    BoardCriteria::fromProjectFilters($livewire->getTableFilterState('queryBuilder')),
                )
            );
    }

    /**
     * Header action: every project the vulnerability currently affects.
     */
    public static function forVulnerability(): Action
    {
        return self::configure(Action::make(self::NAME))
            ->modalDescription(voightTrans('models.board.actions.create_from_vulnerability_description'))
            ->disabled(fn (Vulnerability $record): bool => $record->affectedProjects()->doesntExist())
            ->action(fn (Action $action, Vulnerability $record, array $data) => self::create(
                $action,
                $data,
                $record->affectedProjects()->pluck('id')->all(),
                ['vulnerability_id' => $record->id],
            ));
    }

    /**
     * @template TAction of Action
     *
     * @param  TAction  $action
     * @return TAction
     */
    private static function configure(Action $action): Action
    {
        return $action
            ->label(voightTrans('models.board.actions.create'))
            ->icon(fn (): string | BackedEnum | Htmlable => VoightIcon::ActionCreateBoard->resolve())
            ->schema(BoardFields::make());
    }

    /**
     * @param  array{name: string, members?: array<int, int|string>}  $data
     * @param  array<int, int|string>  $projectIds
     * @param  Criteria|null  $criteria
     */
    private static function create(Action $action, array $data, array $projectIds, ?array $criteria): void
    {
        // The rows can be gone by the time the form is submitted.
        if ($projectIds === []) {
            Notification::make()
                ->warning()
                ->title(voightTrans('models.board.notifications.no_projects'))
                ->send();

            return;
        }

        $board = app(BoardService::class)->create(auth()->user(), $data['name'], $projectIds, $data['members'] ?? [], $criteria);

        $action->redirect(BoardResource::getUrl('view', ['record' => $board]));
    }
}
