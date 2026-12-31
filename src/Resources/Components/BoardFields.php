<?php

namespace Statikbe\FilamentVoight\Resources\Components;

use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\Board;

/**
 * The name and members fields of an upgrade board. Only the owner fills them in.
 */
class BoardFields
{
    /**
     * @param  Board|null  $board  The board being edited: its members stay valid without panel access.
     * @return array{TextInput, Select}
     */
    public static function make(?Board $board = null): array
    {
        return [
            TextInput::make('name')
                ->label(voightTrans('models.board.fields.name'))
                ->required()
                ->maxLength(255),
            Select::make('members')
                ->label(voightTrans('models.board.fields.members'))
                ->helperText(voightTrans('models.board.fields.members_help'))
                ->multiple()
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => self::labels(self::shareableUsers()
                    ->where(fn (Builder $query): Builder => $query
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"))
                    ->orderBy('name')
                    // canAccessPanel() is PHP, so the limit comes after the filter.
                    ->cursor()
                    ->filter(self::canAccessPanel(...))
                    ->take(50)))
                // Also the validation: an id without a label is refused.
                ->getOptionLabelsUsing(function (array $values) use ($board): array {
                    $memberIds = $board?->members()->allRelatedIds();

                    return self::labels(self::shareableUsers()
                        ->whereKey($values)
                        ->cursor()
                        ->filter(fn (Model $user): bool => $memberIds?->contains($user->getKey()) || self::canAccessPanel($user)));
                }),
        ];
    }

    /**
     * The custom columns of a board. The fixed columns are not listed.
     *
     * @return array{Repeater}
     */
    public static function columns(): array
    {
        return [
            Repeater::make('columns')
                ->hiddenLabel()
                ->schema([
                    Hidden::make('id'),
                    TextInput::make('name')
                        ->label(voightTrans('models.board.fields.column_name'))
                        ->required()
                        ->distinct()
                        ->maxLength(50),
                ])
                ->addActionLabel(voightTrans('models.board.actions.add_column'))
                ->reorderableWithButtons()
                ->defaultItems(0),
        ];
    }

    /**
     * @return Builder<Model>
     */
    private static function shareableUsers(): Builder
    {
        return FilamentVoight::config()->getUserModel()::query()->whereKeyNot(auth()->id());
    }

    /**
     * The same rule as Filament's Authenticate middleware.
     */
    private static function canAccessPanel(Model $user): bool
    {
        return $user instanceof FilamentUser
            ? $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())
            : config('app.env') === 'local';
    }

    /**
     * @param  LazyCollection<int, Model>  $users
     * @return array<int|string, string>
     */
    private static function labels(LazyCollection $users): array
    {
        return $users
            ->mapWithKeys(fn (Model $user): array => [$user->getKey() => "{$user->getAttribute('name')} ({$user->getAttribute('email')})"])
            ->all();
    }
}
