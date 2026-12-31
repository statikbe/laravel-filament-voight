<?php

namespace Statikbe\FilamentVoight\Models;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Facades\FilamentVoight;

/**
 * One change of column of a board card, by a user or by an audit run.
 *
 * @property string $id
 * @property string $board_id
 * @property int $project_id
 * @property BoardColumn $from_column
 * @property BoardColumn $to_column
 * @property bool $is_automatic Stored, as a deleted user or audit run leaves no other trace of who moved the card.
 * @property int|null $user_id
 * @property string|null $audit_run_id The run that triggered an automatic move.
 * @property Carbon|null $created_at
 */
class BoardCardMove extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'voight_board_card_moves';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_column' => BoardColumn::class,
            'to_column' => BoardColumn::class,
            'is_automatic' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(FilamentVoight::config()->getUserModel(), 'user_id');
    }

    public function actorName(): string
    {
        if ($this->is_automatic) {
            return voightTrans('models.board.history.system');
        }

        return $this->user instanceof Authenticatable ? Filament::getUserName($this->user) : voightTrans('models.board.history.deleted_user');
    }
}
