<?php

namespace Statikbe\FilamentVoight\Resources\BoardResource\Schemas;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Resources\BoardResource;

class BoardTableSchema
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount([
                'projects',
                'projects as done_projects_count' => fn (Builder $projects): Builder => $projects->where('voight_board_project.column', BoardColumn::Done),
            ]))
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('name')
                    ->label(voightTrans('models.board.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('progress')
                    ->label(voightTrans('models.board.fields.progress'))
                    ->state(fn (Board $record): string => voightTrans('models.board.progress', [
                        'done' => $record->getAttribute('done_projects_count'),
                        'total' => $record->getAttribute('projects_count'),
                    ])),
                TextColumn::make('creator.name')
                    ->label(voightTrans('models.board.fields.owner')),
                TextColumn::make('members.name')
                    ->label(voightTrans('models.board.fields.members'))
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label(voightTrans('fields.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordUrl(fn (Board $record): string => BoardResource::getUrl('view', ['record' => $record]))
            ->defaultSort('created_at', 'desc')
            ->emptyStateDescription(voightTrans('models.board.empty_state'));
    }
}
