<?php

namespace Statikbe\FilamentVoight\Tests\Support;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Statikbe\FilamentVoight\Models\Team;

class User extends Authenticatable implements FilamentUser
{
    use HasApiTokens;
    use Notifiable;

    protected $guarded = [];

    /** Users on the blocked.test domain stand for accounts without panel access. */
    public function canAccessPanel(Panel $panel): bool
    {
        return ! str_ends_with((string) $this->email, '@blocked.test');
    }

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
