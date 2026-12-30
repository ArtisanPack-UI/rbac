---
title: Caching
---

# Caching

The package maintains two caches to keep authorization checks fast under load. Both use the application's default cache store and are tag-scoped when the store supports tags (`redis`, `memcached`, `array`).

## The two caches

### 1. Permission names cache

| Property | Value |
|---|---|
| Purpose | Fast-path the `Gate::before` hook so it only delegates to `hasPermissionTo()` for abilities that actually match a registered permission |
| Cache key | `rbac_permission_names` |
| Content | Array of all `Permission` `name` and `slug` values |
| TTL | `artisanpack.rbac.cache.permission_names_ttl` (default 3600 seconds) |
| Built by | `RbacServiceProvider::getCachedPermissionNames()` |
| Invalidated by | Any change listed in the [invalidation matrix](#invalidation-matrix) |

Without this cache, every `$user->can(...)` call would hit the database to check if the ability is an RBAC permission. With the cache, the check is an `in_array()` lookup against a preloaded array.

### 2. User permissions cache

| Property | Value |
|---|---|
| Purpose | Avoid repeating the recursive role-hierarchy walk on every authorization check for the same user |
| Cache key | per-user, internal to `HasPermissions` |
| Content | The user's resolved permission collection (union of direct + inherited via parent roles) and the version it was loaded under |
| TTL | `artisanpack.rbac.cache.user_permissions_ttl` (default 60 seconds) |
| Built by | `HasPermissions::hasPermissionTo()` on first call |
| Invalidated by | Any change listed in the [invalidation matrix](#invalidation-matrix); manually via `$user->flushPermissionCache()` |

A short TTL (60s default) bounds how long a change the package cannot see, such as a raw database write, stays invisible.

### How invalidation works

Since v1.1.1, every user's entry carries a version that is also kept in the cache under `rbac_permissions_version`. Changing a role, a permission, or the link between them renews the version, which makes every user's entry out of date at once, including those of users who inherit the change through a parent role. Each check reads the version together with the entry: one round trip on stores that can fetch several keys at once, one extra read on tagged stores.

Inside a database transaction, both caches are invalidated when the transaction commits. Until then, the process that made the change reads permissions from the database and leaves the shared cache alone, so uncommitted changes are never visible elsewhere.

If the cache store cannot be reached when a change is saved, the change still succeeds, the error is reported, and existing entries last until their TTL runs out.

## Tag scoping

When the cache store implements `Illuminate\Cache\TaggableStore` (e.g. `redis`, `memcached`, or `array`), both caches are tagged with `artisanpack.rbac.cache.tag` (default `'rbac'`). This lets the package flush only its own entries:

```php
Cache::tags('rbac')->forget('rbac_permission_names');
Cache::tags('rbac')->flush();   // nuke every RBAC cache entry
```

For non-tagged stores (`file`, `database`), the package falls back to plain `Cache::remember()` / `Cache::forget()` calls. Functionality is identical; you just can't bulk-flush only the RBAC entries — you'd have to wait for TTL or call `Cache::flush()` (which clears everything).

## Tuning the TTLs

The defaults work well for most apps. Tune up or down based on your traffic and update frequency:

| Scenario | Suggested adjustment |
|---|---|
| Low-traffic admin app, permissions change daily | Increase both TTLs (e.g. `user_permissions_ttl` → 600, `permission_names_ttl` → 86400) |
| High-traffic public app, permissions rarely change | Keep defaults — the auto-invalidation handles freshness; the cache absorbs the hot path |
| Permissions change via direct DB mutation (no Eloquent) | Drop both TTLs to ~10 seconds so stale data clears quickly, since the package can't see those changes |

## Invalidation matrix

| Mutation path | Permission-names cache | User-permissions cache |
|---|---|---|
| `Permission::create / update / delete` | flushed | flushed for all users |
| `Role::update / delete` | flushed | flushed for all users |
| `$role->permissions()->attach / detach / sync / toggle` | flushed | flushed for all users |
| `$permission->roles()->attach / detach / sync / toggle` | flushed | flushed for all users |
| `$user->roles()->attach / detach` (raw pivot) | not flushed | not flushed |
| `$role->users()->attach / detach` (raw pivot) | not flushed | not flushed |
| `$user->assignRole / removeRole` | not flushed | flushed for that user |
| `user:assign-role` / `user:revoke-role` | not flushed | flushed for that user |
| Model writes with events off (`saveQuietly()`, `withoutEvents()`) | not flushed | not flushed |
| Raw `DB::table('permissions')->insert(...)` | not flushed | not flushed |

After a direct change to one user's roles, call `$user->flushPermissionCache()`. After a raw write to the role or permission tables, invalidate both caches for everyone, once its transaction has committed:

```php
use Illuminate\Cache\TaggableStore;
use Illuminate\Support\Facades\Cache;

if ( Cache::getStore() instanceof TaggableStore ) {
    Cache::tags( config( 'artisanpack.rbac.cache.tag' ) )->flush();
} else {
    // Non-taggable store (file, database) — without the version, every user's entry is out of date.
    Cache::forget( 'rbac_permissions_version' );
    Cache::forget( 'rbac_permission_names' );
}
```

`Cache::tags(...)->flush()` throws `BadMethodCallException` on non-taggable drivers (`file`, `database`). The capability check above lets the same code path work everywhere.

## Disabling the cache

There's no first-class disable flag. The simplest options:

- Set TTLs to `0` — every check effectively bypasses the cache.
- Use the `array` cache driver in CI / testing — the cache lives only for the request.

In production, leave the cache on. The `Gate::before` hook is on every authorization check; a cache miss there is expensive enough that disabling the cache hurts more than it helps.
