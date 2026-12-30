<?php

namespace Statikbe\FilamentVoight\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Statikbe\FilamentVoight\Enums\Concerns\HasOptions;

/**
 * The fixed columns of an upgrade board, in display order.
 */
enum BoardColumn: string implements HasColor, HasLabel
{
    use HasOptions;

    case ToDo = 'to_do';
    case InProgress = 'in_progress';
    case Done = 'done';

    public function label(): string
    {
        return voightTrans('enums.board_column.' . $this->value);
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::ToDo => 'gray',
            self::InProgress => 'info',
            self::Done => 'success',
        };
    }
}
