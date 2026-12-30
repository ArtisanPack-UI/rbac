<?php

declare( strict_types=1 );

namespace Tests\Models;

use ArtisanPackUI\Rbac\Models\Role;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User;

/**
 * User model that defines its own `roles()` relationship instead of using the
 * package's traits.
 */
class PlainUser extends User
{
    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
    ];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany( Role::class, 'role_user', 'user_id', 'role_id' );
    }
}
