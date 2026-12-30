<?php

declare(strict_types=1);

use ArtisanPackUI\Rbac\Models\Permission;
use ArtisanPackUI\Rbac\Models\Role;

return [

    /*
    |--------------------------------------------------------------------------
    | Model Bindings
    |--------------------------------------------------------------------------
    |
    | Concrete classes used for the Role and Permission models. Override these
    | bindings when extending the base models — for example, the CMS framework
    | substitutes its own subclasses so its Users module can attach extra
    | relationships and scopes without forking this package.
    |
    | Any class declared here must extend the corresponding base model so the
    | observers, traits, and migrations continue to work.
    |
    */

    'models' => [
        'role' => Role::class,
        'permission' => Permission::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pivot Tables + Foreign Keys
    |--------------------------------------------------------------------------
    |
    | Names of the pivot tables backing the role-permission and role-user
    | relationships, plus the foreign key naming the user side of the
    | role-user pivot. Override these only when integrating with a legacy
    | schema; the defaults match the migrations shipped in this package.
    |
    */

    'tables' => [
        'role_user' => 'role_user',
        'permission_role' => 'permission_role',
        'users' => 'users',
    ],

    'foreign_keys' => [
        'user' => 'user_id',
    ],

    /*
    |--------------------------------------------------------------------------
    | User Lookup Fields
    |--------------------------------------------------------------------------
    |
    | Columns the `user:assign-role` and `user:revoke-role` Artisan commands
    | will query when the supplied identifier isn't numeric. Defaults to
    | `email` only so the package works on any standard Laravel users table;
    | apps with a `username` column (or other unique handles) should append
    | them here.
    |
    */

    'user_lookup_fields' => ['email'],

    /*
    |--------------------------------------------------------------------------
    | Permission Cache
    |--------------------------------------------------------------------------
    |
    | The HasPermissions trait caches a user's resolved permission list to
    | avoid repeating recursive role-hierarchy walks on every authorization
    | check. Changes made through the Role and Permission models, their
    | `permissions()` and `roles()` relationships, `assignRole()`, and
    | `removeRole()` apply on the next check. Direct changes to a user's
    | `roles()` relationship do not: call `flushPermissionCache()` on the
    | user. Raw writes to the role and permission tables reach many users:
    | docs/advanced/caching.md shows how to invalidate both caches.
    |
    */

    'cache' => [
        'user_permissions_ttl' => 60,
        'permission_names_ttl' => 3600,
        'tag' => 'rbac',
    ],

];
