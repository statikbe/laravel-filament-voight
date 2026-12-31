<?php

namespace Statikbe\FilamentVoight\Resources\BoardResource\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Statikbe\FilamentVoight\Enums\VoightIcon;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Models\BoardCardComment;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Resources\BoardResource;
use Statikbe\FilamentVoight\Resources\Components\BoardFields;
use Statikbe\FilamentVoight\Services\BoardService;

/**
 * The kanban page of one upgrade board, read-only for everyone but the owner and the members. That is checked on the
 * model instead of through a policy: a host's super admin bypasses policies, and boards have no admin override.
 *
 * @method Board getRecord()
 */
class ViewBoard extends Page
{
    use InteractsWithRecord;

    protected static string $resource = BoardResource::class;

    protected string $view = 'filament-voight::boards.view';

    public function mount(int | string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getTitle(): string | Htmlable
    {
        return $this->getRecord()->name;
    }

    public function getBreadcrumb(): string
    {
        return voightTrans('models.board.label');
    }

    public function getSubheading(): ?string
    {
        return collect([
            $this->getRecord()->isArchived() ? voightTrans('models.board.archived') : null,
            $this->getRecord()->criteriaSummary(),
        ])->filter()->implode(' · ') ?: null;
    }

    public function moveCard(int $projectId, string $column, int $index): void
    {
        // Checked on every move, so a removed member is stopped on an open page.
        abort_unless($this->getRecord()->canMoveCards(auth()->user()), 403);

        if (! app(BoardService::class)->moveCard($this->getRecord(), $projectId, $column, $index, auth()->user())) {
            $this->getRecord()->refresh();

            Notification::make()
                ->danger()
                ->title(voightTrans($this->getRecord()->isArchived() ? 'models.board.notifications.archived' : 'models.board.notifications.column_removed'))
                ->send();
        }
    }

    /**
     * The thread of one card, mounted from the card with the `project` argument.
     */
    public function commentsAction(): Action
    {
        return Action::make('comments')
            ->slideOver()
            ->modalHeading(function (array $arguments): string {
                $project = $this->cardProject($arguments);

                return voightTrans('models.board.comments.heading', ['project' => $project->name ?: $project->project_code]);
            })
            ->modalContent(fn (array $arguments): View => view('filament-voight::boards.comments', [
                'comments' => $this->getRecord()->cardComments()->where('project_id', $this->cardProject($arguments)->id)->with('user')->get(),
            ]))
            ->schema(fn (): array => $this->canChangeCards() ? [
                Textarea::make('body')
                    ->label(voightTrans('models.board.comments.body'))
                    ->required()
                    ->maxLength(BoardCardComment::MAX_BODY_LENGTH)
                    ->rows(4),
            ] : [])
            ->modalSubmitAction(fn (Action $action): Action | false => $this->canChangeCards() ? $action->label(voightTrans('models.board.comments.submit')) : false)
            ->action(function (array $arguments, array $data): void {
                abort_unless($this->canChangeCards(), 403);

                $this->getRecord()->cardComments()->create([
                    'project_id' => $this->cardProject($arguments)->id,
                    'user_id' => auth()->id(),
                    'body' => $data['body'],
                ]);
            });
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        $isOwner = fn (Board $record): bool => $record->isOwnedBy(auth()->user());

        return [
            EditAction::make()
                ->label(voightTrans('models.board.actions.edit'))
                ->authorize($isOwner)
                ->hidden(fn (Board $record): bool => $record->isArchived())
                ->schema(fn (Board $record): array => BoardFields::make($record))
                ->mutateRecordDataUsing(fn (Board $record, array $data): array => [...$data, 'members' => $record->members()->allRelatedIds()->all()])
                ->using(fn (Board $record, array $data) => app(BoardService::class)->update($record, $data['name'], $data['members'] ?? [])),
            Action::make('columns')
                ->label(voightTrans('models.board.actions.columns'))
                ->icon(fn (): string | BackedEnum | Htmlable => VoightIcon::ActionBoardColumns->resolve())
                ->color('gray')
                ->authorize($isOwner)
                ->hidden(fn (Board $record): bool => $record->isArchived())
                ->modalDescription(voightTrans('models.board.actions.columns_description'))
                ->fillForm(fn (Board $record): array => ['columns' => $record->customColumns()])
                ->schema(BoardFields::columns())
                ->action(fn (Board $record, array $data) => app(BoardService::class)->saveColumns($record, $data['columns'] ?? [], auth()->user())),
            Action::make('archive')
                ->label(voightTrans('models.board.actions.archive'))
                ->icon(fn (): string | BackedEnum | Htmlable => VoightIcon::ActionArchiveBoard->resolve())
                ->color('gray')
                ->authorize($isOwner)
                ->hidden(fn (Board $record): bool => $record->isArchived())
                ->requiresConfirmation()
                ->modalDescription(voightTrans('models.board.actions.archive_description'))
                ->action(fn (Board $record) => $record->update(['archived_at' => now()])),
            Action::make('restore')
                ->label(voightTrans('models.board.actions.restore'))
                ->icon(fn (): string | BackedEnum | Htmlable => VoightIcon::ActionRestoreBoard->resolve())
                ->color('gray')
                ->authorize($isOwner)
                ->visible(fn (Board $record): bool => $record->isArchived())
                ->action(fn (Board $record) => $record->update(['archived_at' => null])),
            DeleteAction::make()
                ->authorize($isOwner)
                ->modalDescription(voightTrans('models.board.actions.delete_description')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'cards' => $this->getCards()->groupBy('pivot.column'),
            'columns' => $this->getRecord()->columns(),
            'affectedProjectIds' => $this->getRecord()->affectedProjectIds(),
            'affectedInstallIds' => $this->getRecord()->affectedInstallIds(),
            'canMove' => $this->canChangeCards(),
            'commentCounts' => $this->getRecord()->cardComments()->reorder()->toBase()
                ->selectRaw('project_id, count(*) as aggregate')->groupBy('project_id')->pluck('aggregate', 'project_id'),
            'moves' => $this->getRecord()->cardMoves()->with('user')->get()->groupBy('project_id'),
            'showsPackageNames' => count($this->getRecord()->packageIds()) > 1,
        ];
    }

    /**
     * Moving cards and commenting share this rule.
     */
    private function canChangeCards(): bool
    {
        return ! $this->getRecord()->isArchived() && $this->getRecord()->canMoveCards(auth()->user());
    }

    /**
     * The project id comes from the client, so it must be a card of this board.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function cardProject(array $arguments): Project
    {
        return $this->getRecord()->projects()
            ->wherePivot('project_id', (int) ($arguments['project'] ?? 0))
            ->firstOrFail();
    }

    /**
     * The board's projects with, when the board tracks packages, the installed copies of those packages.
     *
     * @return Collection<int, Project>
     */
    private function getCards(): Collection
    {
        $packageIds = $this->getRecord()->packageIds();

        return $this->getRecord()->projects()
            ->with([
                'customer',
                'team',
                'tags',
                'environments' => fn (HasMany $environments) => $environments
                    ->whereHas('environmentPackages', fn ($installed) => $installed->whereIn('package_id', $packageIds))
                    ->orderBy('name'),
                'environments.environmentPackages' => fn (HasMany $installed) => $installed
                    ->whereIn('package_id', $packageIds)
                    ->with('package')
                    ->orderBy('version_sort'),
            ])
            ->orderByPivot('position')
            ->get();
    }
}
