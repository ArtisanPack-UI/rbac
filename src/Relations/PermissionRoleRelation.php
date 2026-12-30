<?php

/**
 * Relationship between roles and permissions.
 *
 * @package    ArtisanPack_UI
 * @subpackage Rbac
 *
 * @author     Jacob Martella <support@artisanpackui.dev>
 *
 * @since      1.1.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Rbac\Relations;

use ArtisanPackUI\Rbac\Support\PermissionCache;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * BelongsToMany that invalidates cached permissions when its pivot rows
 * change. Laravel fires no model events for these writes. Every other write
 * method (sync, toggle, save, create, ...) goes through the ones below.
 *
 * @internal
 *
 * @since 1.1.1
 */
class PermissionRoleRelation extends BelongsToMany
{
    /**
     * {@inheritDoc}
     */
    public function attach( $ids, array $attributes = [], $touch = true ): void
    {
        parent::attach( $ids, $attributes, $touch );

        $this->invalidatePermissionCache();
    }

    /**
     * {@inheritDoc}
     */
    public function detach( $ids = null, $touch = true )
    {
        $detached = parent::detach( $ids, $touch );

        if ( $detached > 0 ) {
            $this->invalidatePermissionCache();
        }

        return $detached;
    }

    /**
     * {@inheritDoc}
     */
    public function updateExistingPivot( $id, array $attributes, $touch = true )
    {
        $updated = parent::updateExistingPivot( $id, $attributes, $touch );

        if ( $updated > 0 ) {
            $this->invalidatePermissionCache();
        }

        return $updated;
    }

    protected function invalidatePermissionCache(): void
    {
        app( PermissionCache::class )->invalidate( $this->getQuery()->getConnection() );
    }
}
