<?php

namespace Statikbe\FilamentVoight\Resources\BoardResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Statikbe\FilamentVoight\Enums\VoightIcon;
use Statikbe\FilamentVoight\Resources\BoardResource;
use Statikbe\FilamentVoight\Resources\Concerns\HasCountedTabs;

class ListBoards extends ListRecords
{
    use HasCountedTabs;

    protected static string $resource = BoardResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'active' => $this->countedTab(
                'tabs.boards.active',
                VoightIcon::ListTabBoardsActive,
                fn (Builder $query): Builder => $query->whereNull('archived_at'),
            ),
            'archived' => $this->countedTab(
                'tabs.boards.archived',
                VoightIcon::ListTabBoardsArchived,
                fn (Builder $query): Builder => $query->whereNotNull('archived_at'),
            ),
        ];
    }
}
