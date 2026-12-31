<?php

namespace Statikbe\FilamentVoight\Models;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Statikbe\FilamentVoight\Facades\FilamentVoight;

/**
 * A plain text note on a board card.
 *
 * @property string $id
 * @property string $board_id
 * @property int $project_id
 * @property int|null $user_id Null when the author was deleted.
 * @property string $body
 * @property Carbon|null $created_at
 */
class BoardCardComment extends Model
{
    use HasFactory;
    use HasUlids;

    public const UPDATED_AT = null;

    public const MAX_BODY_LENGTH = 2000;

    protected $table = 'voight_board_card_comments';

    protected $guarded = [];

    /**
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(FilamentVoight::config()->getUserModel(), 'user_id');
    }

    public function authorName(): string
    {
        return $this->user instanceof Authenticatable ? Filament::getUserName($this->user) : voightTrans('models.board.history.deleted_user');
    }
}
