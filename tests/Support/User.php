<?php

namespace Statikbe\FilamentVoight\Tests\Support;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Statikbe\FilamentVoight\Models\Team;

class User extends Authenticatable
{
    use HasApiTokens;
    use Notifiable;

    protected $guarded = [];

    /**
     * The inverse of Team::users(), which the host application's user model provides.
     *
     * @return BelongsToMany<Team, $this>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'voight_team_user');
    }
}
