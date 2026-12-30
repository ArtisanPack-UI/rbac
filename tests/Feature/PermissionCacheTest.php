<?php

declare( strict_types=1 );

use ArtisanPackUI\Rbac\Models\Permission;
use ArtisanPackUI\Rbac\Models\Role;
use ArtisanPackUI\Rbac\Support\PermissionCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\TaggableStore;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Tests\Models\Cms\Permission as CmsPermission;
use Tests\Models\Cms\Role as CmsRole;
use Tests\Models\TestUser;

/**
 * Directory for the file store, unique to this process.
 */
function fileCachePath(): string
{
    return sys_get_temp_dir() . '/rbac-permission-cache-tests-' . getmypid();
}

/**
 * Switch to the given cache store. `array` supports tags, `file` does not.
 */
function useCacheStore( string $store ): void
{
    config()->set( 'cache.stores.file.path', fileCachePath() );
    config()->set( 'cache.default', $store );
    Cache::flush();
}

/**
 * Check an ability the way a new request would, with a fresh user instance.
 */
function freshCan( TestUser $user, string $ability ): bool
{
    return TestUser::findOrFail( $user->id )->can( $ability );
}

/**
 * Count the queries a callback runs.
 */
function countQueries( Closure $callback ): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    DB::disableQueryLog();

    return count( DB::getQueryLog() );
}

beforeEach( function (): void {
    $this->publish = Permission::create( ['name' => 'publish'] );
    $this->review  = Permission::create( ['name' => 'review'] );
    $this->parent  = Role::create( ['name' => 'staff'] );
    $this->child   = Role::create( ['name' => 'editor', 'parent_id' => $this->parent->id] );

    $this->holder  = TestUser::create( ['name' => 'Holder', 'email' => 'holder@example.com'] );
    $this->inherit = TestUser::create( ['name' => 'Inheritor', 'email' => 'inheritor@example.com'] );
    $this->holder->roles()->attach( $this->parent );
    $this->inherit->roles()->attach( $this->child );
} );

afterEach( function (): void {
    File::deleteDirectory( fileCachePath() );
} );

dataset( 'cache stores', ['taggable' => 'array', 'not taggable' => 'file'] );

dataset( 'grants', [
    'role attach'                   => fn () => $this->parent->permissions()->attach( $this->publish ),
    'role sync'                     => fn () => $this->parent->permissions()->sync( [$this->publish->id] ),
    'role syncWithoutDetaching'     => fn () => $this->parent->permissions()->syncWithoutDetaching( $this->publish->id ),
    'role toggle'                   => fn () => $this->parent->permissions()->toggle( $this->publish ),
    'role save'                     => fn () => $this->parent->permissions()->save( $this->publish ),
    'permission attach'             => fn () => $this->publish->roles()->attach( $this->parent ),
    'permission sync'               => fn () => $this->publish->roles()->sync( [$this->parent->id] ),
    'subclass of the role model'    => fn () => CmsRole::find( $this->parent->id )->syncPermissions( [$this->publish->id] ),
    'attach with model events off'  => fn () => Model::withoutEvents( fn () => $this->parent->permissions()->attach( $this->publish ) ),
] );

dataset( 'removals', [
    'role detach'                => fn () => $this->parent->permissions()->detach( $this->publish ),
    'role detach all'            => fn () => $this->parent->permissions()->detach(),
    'role sync'                  => fn () => $this->parent->permissions()->sync( [$this->review->id] ),
    'permission detach'          => fn () => $this->publish->roles()->detach( $this->parent ),
    'permission sync'            => fn () => $this->publish->roles()->sync( [] ),
    'subclass of the role model' => fn () => CmsRole::find( $this->parent->id )->syncPermissions( [] ),
    'permission deleted'         => fn () => $this->publish->delete(),
    'permission renamed'         => fn () => $this->publish->update( ['name' => 'release', 'slug' => 'release'] ),
    'role deleted'               => fn () => $this->parent->delete(),
] );

it( 'applies a grant on the next check', function ( string $store, Closure $grant ): void {
    useCacheStore( $store );

    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
    expect( freshCan( $this->inherit, 'publish' ) )->toBeFalse();

    $grant->call( $this );

    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();
    expect( freshCan( $this->inherit, 'publish' ) )->toBeTrue();
} )->with( 'cache stores' )->with( 'grants' );

it( 'applies a removal on the next check', function ( string $store, Closure $remove ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );

    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();
    expect( freshCan( $this->inherit, 'publish' ) )->toBeTrue();

    $remove->call( $this );

    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
    expect( freshCan( $this->inherit, 'publish' ) )->toBeFalse();
    expect( TestUser::find( $this->holder->id )->hasPermissionTo( 'publish' ) )->toBeFalse();
} )->with( 'cache stores' )->with( 'removals' );

it( 'grants a renamed permission under its new name', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );

    expect( freshCan( $this->holder, 'release' ) )->toBeFalse();
    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();

    $this->publish->update( ['name' => 'release', 'slug' => 'release'] );

    expect( freshCan( $this->holder, 'release' ) )->toBeTrue();
} )->with( 'cache stores' );

it( 'covers a permission subclass that is not the configured model', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );
    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();

    // A package may bind its models after this one has booted.
    CmsPermission::find( $this->publish->id )->update( ['name' => 'release', 'slug' => 'release'] );

    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
    expect( freshCan( $this->holder, 'release' ) )->toBeTrue();
} )->with( 'cache stores' );

it( 'saves changes while the cache store is unavailable', function (): void {
    // A database store without its table, as during a fresh install.
    config()->set( 'cache.stores.database', ['driver' => 'database', 'table' => 'no_such_table', 'connection' => null] );
    config()->set( 'cache.default', 'database' );
    Exceptions::fake();

    $this->parent->permissions()->attach( $this->publish );
    Permission::create( ['name' => 'export'] );

    expect( $this->parent->permissions()->count() )->toBe( 1 );
    expect( Permission::where( 'name', 'export' )->exists() )->toBeTrue();
    Exceptions::assertReported( QueryException::class );
} );

it( 'applies a changed parent on the next check', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );

    expect( freshCan( $this->inherit, 'publish' ) )->toBeTrue();

    $this->child->update( ['parent_id' => null] );

    expect( freshCan( $this->inherit, 'publish' ) )->toBeFalse();

    $this->child->update( ['parent_id' => $this->parent->id] );

    expect( freshCan( $this->inherit, 'publish' ) )->toBeTrue();
} )->with( 'cache stores' );

it( 'applies the deletion of a role in the middle of a hierarchy', function ( string $store ): void {
    useCacheStore( $store );

    // The deleted role has no permissions of its own to detach.
    $grandchild = Role::create( ['name' => 'intern', 'parent_id' => $this->child->id] );
    $this->parent->permissions()->attach( $this->publish );
    $this->inherit->roles()->sync( [$grandchild->id] );

    expect( freshCan( $this->inherit, 'publish' ) )->toBeTrue();

    $this->child->delete();

    expect( freshCan( $this->inherit, 'publish' ) )->toBeFalse();
} )->with( 'cache stores' );

it( 'does not cache permissions from relations loaded before the change', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );

    $longLived = TestUser::find( $this->holder->id );
    $longLived->load( 'roles.permissions' );
    expect( $longLived->can( 'publish' ) )->toBeTrue();

    $this->parent->permissions()->detach( $this->publish );

    // The instance that still has the old relations loaded checks first, so
    // it is the one that fills the shared cache.
    expect( $longLived->can( 'publish' ) )->toBeFalse();
    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
} )->with( 'cache stores' );

it( 'discards permissions loaded before a change but stored after it', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );

    $stale = resolve( PermissionCache::class )->remember( 'race', 60, function () {
        $loaded = $this->parent->permissions()->get();
        $this->parent->permissions()->detach( $this->publish );

        return $loaded;
    } );

    expect( $stale )->toHaveCount( 1 );
    expect( resolve( PermissionCache::class )->remember( 'race', 60, fn () => $this->parent->permissions()->get() ) )
        ->toHaveCount( 0 );
} )->with( 'cache stores' );

it( 'keeps uncommitted changes to itself and announces them on commit', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );
    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();

    // A second instance stands in for another process that shares the cache.
    $other     = new PermissionCache;
    $committed = Permission::whereKey( $this->publish->id )->get();

    expect( $other->remember( 'other', 60, fn () => $committed ) )->toHaveCount( 1 );

    DB::beginTransaction();
    $this->parent->permissions()->detach( $this->publish );

    // The process that made the change sees it straight away.
    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();

    // The other one still sees, and may cache, what is committed.
    expect( $other->remember( 'other', 60, fn () => collect() ) )->toHaveCount( 1 );
    expect( $other->remember( 'late', 60, fn () => $committed ) )->toHaveCount( 1 );
    DB::commit();

    expect( $other->remember( 'other', 60, fn () => collect() ) )->toHaveCount( 0 );
    expect( $other->remember( 'late', 60, fn () => collect() ) )->toHaveCount( 0 );
    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
} )->with( 'cache stores' );

it( 'forgets changes that are rolled back', function ( string $store ): void {
    useCacheStore( $store );
    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();

    DB::beginTransaction();
    $this->parent->permissions()->attach( $this->publish );
    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();
    DB::rollBack();

    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();

    app()->forgetInstance( PermissionCache::class );
    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
} )->with( 'cache stores' );

it( 'forgets permission names that are rolled back', function ( string $store ): void {
    useCacheStore( $store );
    Gate::define( 'temporary', fn () => true );
    expect( freshCan( $this->holder, 'temporary' ) )->toBeTrue();

    DB::beginTransaction();
    Permission::create( ['name' => 'temporary'] );
    expect( freshCan( $this->holder, 'temporary' ) )->toBeFalse();
    DB::rollBack();

    app()->forgetInstance( PermissionCache::class );
    expect( freshCan( $this->holder, 'temporary' ) )->toBeTrue();

    // A deletion that is rolled back leaves the name in place.
    Gate::define( 'review', fn () => true );
    DB::beginTransaction();
    $this->review->delete();
    expect( freshCan( $this->holder, 'review' ) )->toBeTrue();
    DB::rollBack();

    app()->forgetInstance( PermissionCache::class );
    expect( freshCan( $this->holder, 'review' ) )->toBeFalse();
} )->with( 'cache stores' );

it( 'refreshes the permission names once a rename is committed', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );
    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();

    DB::beginTransaction();
    $this->publish->update( ['name' => 'release', 'slug' => 'release'] );

    // Another process caches the names that are still committed.
    $cache = 'array' === $store ? Cache::tags( ['rbac'] ) : Cache::store();
    $cache->put( 'rbac_permission_names', ['publish', 'review'], 3600 );
    DB::commit();

    expect( freshCan( $this->holder, 'release' ) )->toBeTrue();
} )->with( 'cache stores' );

it( 'announces a commit while another connection has a transaction open', function ( string $store, string $end ): void {
    useCacheStore( $store );
    config()->set( 'database.connections.bare', ['driver' => 'sqlite', 'database' => ':memory:'] );
    $bare  = DB::connection( 'bare' );
    $other = new PermissionCache();
    $other->remember( 'other', 60, fn () => collect( ['old'] ) );

    DB::beginTransaction();
    $bare->beginTransaction();
    $this->parent->permissions()->attach( $this->publish );
    DB::commit();

    expect( $other->remember( 'other', 60, fn () => collect() ) )->toHaveCount( 0 );
    expect( resolve( PermissionCache::class )->hasPendingChanges() )->toBeFalse();
    $bare->{$end}();
} )->with( 'cache stores' )->with( ['commit', 'rollBack'] );

it( 'waits for its own commit when another connection commits first', function ( string $store ): void {
    useCacheStore( $store );
    config()->set( 'database.connections.bare', ['driver' => 'sqlite', 'database' => ':memory:'] );
    $bare  = DB::connection( 'bare' );
    $other = new PermissionCache();

    DB::beginTransaction();
    $bare->beginTransaction();
    $this->parent->permissions()->attach( $this->publish );
    $bare->commit();

    // Another process caches what is still committed.
    $other->remember( 'other', 60, fn () => collect( ['old'] ) );
    expect( resolve( PermissionCache::class )->hasPendingChanges() )->toBeTrue();
    DB::commit();

    expect( $other->remember( 'other', 60, fn () => collect() ) )->toHaveCount( 0 );
} )->with( 'cache stores' );

it( 'settles each connection on its own outside of a test transaction', function ( string $store ): void {
    useCacheStore( $store );
    app()->instance( 'db.transactions', new DatabaseTransactionsManager() );
    config()->set( 'database.connections.first', ['driver' => 'sqlite', 'database' => ':memory:'] );
    config()->set( 'database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:'] );
    $first  = DB::connection( 'first' );
    $second = DB::connection( 'second' );
    $cache  = resolve( PermissionCache::class );
    $other  = new PermissionCache();

    $first->beginTransaction();
    $first->beginTransaction();
    $second->beginTransaction();
    $cache->invalidate( $first );
    $second->commit();
    $first->commit();
    $other->remember( 'other', 60, fn () => collect( ['old'] ) );
    expect( $cache->hasPendingChanges() )->toBeTrue();

    $second->beginTransaction();
    $first->commit();
    expect( $other->remember( 'other', 60, fn () => collect() ) )->toHaveCount( 0 );
    $second->rollBack();
} )->with( 'cache stores' );

it( 'reports a cache store that refuses the invalidation', function (): void {
    Exceptions::fake();
    Cache::extend( 'refusing', fn () => Cache::repository( new class() extends ArrayStore {
        public function forever( $key, $value )
        {
            return false;
        }
    } ) );
    config()->set( 'cache.stores.refusing', ['driver' => 'refusing'] );
    config()->set( 'cache.default', 'refusing' );

    $this->publish->update( ['name' => 'release'] );

    expect( $this->publish->fresh()->name )->toBe( 'release' );
    Exceptions::assertReported( RuntimeException::class );
} );

it( 'reports nothing without a cache', function (): void {
    Exceptions::fake();
    config()->set( 'cache.stores.null', ['driver' => 'null'] );
    config()->set( 'cache.default', 'null' );

    $this->parent->permissions()->attach( $this->publish );

    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();
    Exceptions::assertNothingReported();
} );

it( 'applies raw writes after the documented invalidation', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );
    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();

    DB::table( 'permissions' )->where( 'id', $this->publish->id )->update( ['name' => 'release', 'slug' => 'release'] );

    if ( Cache::getStore() instanceof TaggableStore ) {
        Cache::tags( config( 'artisanpack.rbac.cache.tag' ) )->flush();
    } else {
        Cache::forget( 'rbac_permissions_version' );
        Cache::forget( 'rbac_permission_names' );
    }

    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
    expect( freshCan( $this->holder, 'release' ) )->toBeTrue();
} )->with( 'cache stores' );

it( 'invalidates on a connection without a surrounding transaction', function ( string $store ): void {
    useCacheStore( $store );

    // RefreshDatabase wraps the default connection in a transaction.
    config()->set( 'database.connections.bare', ['driver' => 'sqlite', 'database' => ':memory:'] );
    $connection = DB::connection( 'bare' );
    $cache      = resolve( PermissionCache::class );
    $loads      = 0;
    $read       = function () use ( $cache, &$loads ): int {
        $cache->remember( 'bare', 60, function () use ( &$loads ) {
            $loads++;

            return collect();
        } );

        return $loads;
    };

    expect( [$read(), $read()] )->toBe( [1, 1] );

    $cache->invalidate( $connection );
    expect( $cache->hasPendingChanges() )->toBeFalse();
    expect( [$read(), $read()] )->toBe( [2, 2] );

    // Reads skip the cache until the transaction ends.
    $connection->beginTransaction();
    $cache->invalidate( $connection );
    expect( [$read(), $read()] )->toBe( [3, 4] );
    $connection->rollBack();

    expect( [$read(), $read()] )->toBe( [5, 5] );
} )->with( 'cache stores' );

it( 'serves repeated checks from the cache', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );
    $user = TestUser::find( $this->holder->id );
    $user->can( 'publish' );

    expect( countQueries( fn () => $user->can( 'publish' ) ) )->toBe( 0 );

    // Changing nothing does not empty the cache.
    $this->parent->permissions()->sync( [$this->publish->id] );
    $this->parent->permissions()->detach( $this->review );

    expect( countQueries( fn () => $user->can( 'publish' ) ) )->toBe( 0 );
} )->with( 'cache stores' );

it( 'reloads after flushPermissionCache', function ( string $store ): void {
    useCacheStore( $store );
    $this->parent->permissions()->attach( $this->publish );
    expect( freshCan( $this->holder, 'publish' ) )->toBeTrue();

    $this->holder->roles()->detach();
    $this->holder->flushPermissionCache();

    expect( freshCan( $this->holder, 'publish' ) )->toBeFalse();
} )->with( 'cache stores' );

it( 'resolves several roles while lazy loading is prevented', function (): void {
    $this->parent->permissions()->attach( $this->publish );
    $this->holder->roles()->attach( $this->child );
    $user = TestUser::with( 'roles.permissions', 'roles.parent.permissions' )->find( $this->holder->id );

    Model::preventLazyLoading();

    try {
        expect( $user->can( 'publish' ) )->toBeTrue();
    } finally {
        Model::preventLazyLoading( false );
    }
} );

it( 'resolves relations set by hand on an unsaved user', function (): void {
    $this->parent->permissions()->attach( $this->publish );

    $user = new TestUser( ['name' => 'Preview', 'email' => 'preview@example.com'] );
    $user->setRelation( 'roles', collect( [$this->parent] ) );

    expect( $user->can( 'publish' ) )->toBeTrue();
} );
