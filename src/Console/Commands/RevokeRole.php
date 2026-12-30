<?php

/**
 * `user:revoke-role` Artisan command.
 *
 * @package    ArtisanPack_UI
 * @subpackage Rbac
 *
 * @author     Jacob Martella <support@artisanpackui.dev>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Rbac\Console\Commands;

use ArtisanPackUI\Rbac\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Revokes a role from a user. Idempotent — revoking a role the user
 * doesn't hold is a no-op (no event fires).
 *
 * @since 1.0.0
 */
class RevokeRole extends Command
{
    protected $signature = 'user:revoke-role {user : The user ID, email, or username} {role : The role name or slug}';

    protected $description = 'Revoke a role from a user';

    public function handle(): int
    {
        $userModel = config( 'auth.providers.users.model' );
        $roleModel = config( 'artisanpack.rbac.models.role', Role::class );

        $userArgument = $this->argument( 'user' );
        $roleArgument = $this->argument( 'role' );
        // Name first, slug fallback — two queries so a name/slug collision
        // can't resolve to the wrong row.
        $role = $roleModel::where( 'name', $roleArgument )->first()
            ?? $roleModel::where( 'slug', $roleArgument )->first();

        $user = $this->resolveUser( $userModel, $userArgument );

        if ( ! $user ) {
            $this->error( 'User not found.' );

            return self::FAILURE;
        }

        if ( ! $role ) {
            $this->error( 'Role not found.' );

            return self::FAILURE;
        }

        $detached = $user->roles()->detach( $role->getKey() );

        if ( method_exists( $user, 'flushPermissionCache' ) ) {
            $user->flushPermissionCache();
        }

        if ( $detached > 0 ) {
            Event::dispatch( 'rbac.user.role_removed', [$user, $role] );
            doAction( 'ap.rbac.role.revoked', $user, $role );
        }

        $this->info( "Role `{$role->name}` revoked from user `{$user->name}` successfully." );

        return self::SUCCESS;
    }

    /**
     * Resolve a user by ID (numeric) or by any of the configured lookup
     * fields. Skips lookup fields whose columns are missing on the users
     * table so this works against any standard Laravel schema.
     *
     * @param  class-string<Model>  $userModel
     */
    protected function resolveUser( string $userModel, string $identifier )
    {
        if ( is_numeric( $identifier ) ) {
            return $userModel::find( $identifier );
        }

        $table  = (new $userModel)->getTable();
        $fields = (array) config( 'artisanpack.rbac.user_lookup_fields', ['email'] );

        $query = $userModel::query();
        $any   = false;

        foreach ( $fields as $field ) {
            if ( ! Schema::hasColumn( $table, $field ) ) {
                continue;
            }

            $query->orWhere( $field, $identifier );
            $any = true;
        }

        return $any ? $query->first() : null;
    }
}
