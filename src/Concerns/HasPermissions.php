<?php

/**
 * HasPermissions trait.
 *
 * @package    ArtisanPack_UI
 * @subpackage Rbac
 *
 * @author     Jacob Martella <support@artisanpackui.dev>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Rbac\Concerns;

use ArtisanPackUI\Rbac\Models\Role;
use ArtisanPackUI\Rbac\Support\PermissionCache;
use Illuminate\Support\Collection;

/**
 * Add permission resolution to an authenticatable model.
 *
 * Walks the role hierarchy to compute the effective permission set, caching
 * the result per-user. Pair with {@see HasRoles} so the model exposes a
 * `roles()` relationship and `parent`/`children` chain to walk.
 */
trait HasPermissions
{
    public function hasPermissionTo( string $permission ): bool
    {
        return in_array( $permission, $this->getAbilities(), true );
    }

    /**
     * Return the flat list of ability strings this user can perform.
     *
     * Collects the `name` and `slug` of every permission reachable through
     * the user's roles (walking the parent hierarchy), then passes the list
     * through the `ap.rbac.abilitiesForUser` filter so external sources
     * (LDAP groups, feature flags, tenant policies) can extend or override
     * it.
     *
     * @since 1.1.0
     *
     * @return array<int, string>
     */
    public function getAbilities(): array
    {
        $permissions = $this->resolvePermissions();

        $abilities = array_values( array_unique( array_merge(
            $permissions->pluck( 'name' )->all(),
            $permissions->pluck( 'slug' )->all(),
        ) ) );

        return applyFilters( 'ap.rbac.abilitiesForUser', $abilities, $this );
    }

    /**
     * Backwards-compatible alias retained for callers that still use the
     * pre-extraction method name.
     */
    public function hasPermission( string $permission ): bool
    {
        return $this->hasPermissionTo( $permission );
    }

    public function flushPermissionCache(): void
    {
        app( PermissionCache::class )->forget( $this->versionedPermissionCacheKey() );
    }

    protected function resolvePermissions(): Collection
    {
        return app( PermissionCache::class )->remember(
            $this->versionedPermissionCacheKey(),
            (int) config( 'artisanpack.rbac.cache.user_permissions_ttl', 60 ),
            fn () => $this->loadAllPermissions(),
        );
    }

    /**
     * Load the permissions from the database. Relations already loaded on a
     * saved user may predate the latest change, and the result is cached for
     * every other instance of this user, so they are not used.
     */
    protected function loadAllPermissions(): Collection
    {
        $all   = collect();
        $roles = $this->exists && $this->isRelation( 'roles' )
            ? $this->roles()->with( ['permissions', 'parent'] )->get()
            : $this->roles;

        $roles->each( function ( $role ) use ( &$all ): void {
            $all = $all->merge( $this->collectPermissionsForRole( $role ) );
        } );

        return $all;
    }

    /**
     * @param  array<int, int>  $visited
     */
    protected function collectPermissionsForRole( Role $role, array $visited = [] ): Collection
    {
        if ( in_array( $role->getKey(), $visited, true ) ) {
            return collect();
        }

        $role->loadMissing( ['permissions', 'parent'] );

        $visited[]   = $role->getKey();
        $permissions = $role->permissions;

        if ( $role->parent ) {
            $permissions = $permissions->merge( $this->collectPermissionsForRole( $role->parent, $visited ) );
        }

        return $permissions;
    }

    protected function permissionCacheKey(): string
    {
        return 'permissions_for_user_' . $this->getKey();
    }

    /**
     * Key of the versioned entry. Releases before 1.1.1 stored a bare
     * collection under the plain key, and may share the cache during a deploy.
     */
    protected function versionedPermissionCacheKey(): string
    {
        return $this->permissionCacheKey() . '.versioned';
    }
}
