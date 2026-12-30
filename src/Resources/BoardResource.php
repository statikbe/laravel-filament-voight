<?php

namespace Statikbe\FilamentVoight\Resources;

use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Statikbe\FilamentVoight\Enums\VoightIcon;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Resources\BoardResource\Pages\ListBoards;
use Statikbe\FilamentVoight\Resources\BoardResource\Pages\ViewBoard;
use Statikbe\FilamentVoight\Resources\BoardResource\Schemas\BoardTableSchema;

class BoardResource extends Resource
{
    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 4;

    public static function getModel(): string
    {
        return FilamentVoight::config()->getBoardModel();
    }

    public static function getNavigationIcon(): string | BackedEnum | Htmlable | null
    {
        return VoightIcon::NavigationBoards->resolve();
    }

    public static function getNavigationGroup(): ?string
    {
        return voightTrans('navigation.settings');
    }

    public static function getModelLabel(): string
    {
        return voightTrans('models.board.label');
    }

    public static function getPluralModelLabel(): string
    {
        return voightTrans('models.board.plural');
    }

    /**
     * Only boards the user owns or is a member of. This feeds the list, the board page and global search.
     *
     * @return Builder<Board>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Board> $query */
        $query = parent::getEloquentQuery();

        return $query->visibleTo(auth()->user());
    }

    /**
     * Boards are created from a filtered table or a vulnerability, see CreateBoardAction.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return BoardTableSchema::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBoards::route('/'),
            'view' => ViewBoard::route('/{record}'),
        ];
    }
}
