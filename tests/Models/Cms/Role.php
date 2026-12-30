<?php

declare( strict_types=1 );

namespace Tests\Models\Cms;

use ArtisanPackUI\Rbac\Models\Role as RbacRole;

/**
 * Role subclass that syncs its own permissions, the way downstream packages
 * such as cms-framework do.
 */
class Role extends RbacRole
{
    /**
     * @param  array<int, int>  $permissionIds
     */
    public function syncPermissions( array $permissionIds ): void
    {
        $this->permissions()->sync( $permissionIds );
    }
}
