<?php

/**
 * Permission cache.
 *
 * @package    ArtisanPack_UI
 * @subpackage Rbac
 *
 * @author     Jacob Martella <support@artisanpackui.dev>
 *
 * @since      1.1.1
 */

declare( strict_types=1 );

namespace ArtisanPackUI\Rbac\Support;

use Closure;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\TaggableStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Caches resolved permissions together with a shared version token.
 *
 * An entry only counts while its token matches the current one, so renewing
 * the token makes every user's entry out of date at once, on any cache store.
 * The token is read before permissions are loaded: a set that was loaded
 * before a change can never be stored under the token that follows it.
 *
 * Tokens are random rather than counted, so losing the token (eviction, a
 * cleared cache) can never bring an old entry back.
 *
 * @internal
 *
 * @since 1.1.1
 */
class PermissionCache
{
    /**
     * Key of the list of permission names the Gate integration keeps.
     */
    public const NAMES_KEY = 'rbac_permission_names';

    protected const VERSION_KEY = 'rbac_permissions_version';

    /**
     * Connections with an open transaction that changed roles or permissions.
     *
     * @var array<string, Connection>
     */
    protected array $pending = [];

    /**
     * Get the permissions cached under a key, loading them when the entry is
     * missing or out of date.
     *
     * @since 1.1.1
     *
     * @param  Closure(): Collection  $loader
     */
    public function remember( string $key, int $ttl, Closure $loader ): Collection
    {
        if ( $this->hasPendingChanges() ) {
            return $loader();
        }

        // Both keys in one call, which is a single query on the database store.
        $store   = $this->store();
        $values  = $store->many( [self::VERSION_KEY, $key] );
        $version = $values[self::VERSION_KEY] ?? null;
        $cached  = $values[ $key ] ?? null;

        if ( ! is_string( $version ) ) {
            $version = $this->renewVersion();
        } elseif (
            is_array( $cached )
            && ( $cached['version'] ?? null ) === $version
            && ( $cached['permissions'] ?? null ) instanceof Collection
        ) {
            return $cached['permissions'];
        }

        $permissions = $loader();

        $store->put( $key, ['version' => $version, 'permissions' => $permissions], $ttl );

        return $permissions;
    }

    /**
     * Forget a single entry.
     *
     * @since 1.1.1
     */
    public function forget( string $key ): void
    {
        $this->store()->forget( $key );
    }

    /**
     * Make every cached entry, and the list of permission names, out of date
     * after a role or permission change.
     *
     * Inside a transaction this happens on commit. Any earlier would let
     * another process cache the old, still committed data again. Until then
     * this process reads from the database.
     *
     * @since 1.1.1
     */
    public function invalidate( Connection $connection ): void
    {
        if ( 0 === $connection->transactionLevel() ) {
            $this->expireAll();

            return;
        }

        $name                   = (string) $connection->getName();
        $this->pending[ $name ] = $connection;

        // Runs before the callbacks that are registered after it, but Laravel
        // may attach it to a transaction on another connection. The committed
        // event of this connection then settles the change.
        $connection->afterCommit( fn () => $this->settle( $connection ) );
    }

    /**
     * Expire the cache when the outermost transaction of a connection that
     * changed roles or permissions was committed.
     *
     * @since 1.1.1
     */
    public function settle( Connection $connection ): void
    {
        $name = (string) $connection->getName();

        // The manager knows about the transaction that wraps a test.
        if (
            isset( $this->pending[ $name ] )
            && app( 'db.transactions' )->afterCommitCallbacksShouldBeExecuted( $connection->transactionLevel() )
        ) {
            unset( $this->pending[ $name ] );
            $this->expireAll();
        }
    }

    /**
     * Whether this process has uncommitted role or permission changes, which
     * must not reach the shared cache.
     *
     * @since 1.1.1
     */
    public function hasPendingChanges(): bool
    {
        foreach ( $this->pending as $connection ) {
            if ( $connection->transactionLevel() > 0 ) {
                return true;
            }
        }

        // The transaction ended without running the commit callback, which
        // is what happens on a rollback.
        if ( [] !== $this->pending ) {
            $this->pending = [];
            $this->expireAll();
        }

        return false;
    }

    /**
     * The change itself is already saved, so a cache store that cannot be
     * reached (a database store has no table yet during a fresh install) is
     * reported instead of failing the caller. Entries then live out their TTL.
     */
    protected function expireAll(): void
    {
        try {
            $renewed = $this->store()->forever( self::VERSION_KEY, Str::random( 32 ) );

            // Some stores return false instead of throwing. The null store
            // always does, and has nothing to expire.
            if ( ! $renewed && ! Cache::getStore() instanceof NullStore ) {
                report( new RuntimeException( 'The RBAC permission cache could not be invalidated. Cached permissions last until their TTL runs out.' ) );
            }

            $this->store()->forget( self::NAMES_KEY );
        } catch ( Throwable $e ) {
            report( $e );
        }
    }

    protected function renewVersion(): string
    {
        $version = Str::random( 32 );

        $this->store()->forever( self::VERSION_KEY, $version );

        return $version;
    }

    protected function store(): Repository
    {
        if ( Cache::getStore() instanceof TaggableStore ) {
            return Cache::tags( [config( 'artisanpack.rbac.cache.tag', 'rbac' )] );
        }

        return Cache::store();
    }
}
