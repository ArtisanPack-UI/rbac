<?php

declare( strict_types=1 );

use ArtisanPackUI\Hooks\Facades\Action;
use ArtisanPackUI\Rbac\Models\Permission;
use ArtisanPackUI\Rbac\Models\Role;
use Illuminate\Support\Facades\Event;
use Tests\Models\PlainUser;
use Tests\Models\TestUser;

beforeEach( function (): void {
    $this->fired = [];

    $record = fn ( string $name ) => function ( $user, $role ) use ( $name ): void {
        $this->fired[] = [$name, $user::class, $user->getKey(), $role->getKey()];
    };

    Event::listen( 'rbac.user.role_assigned', $record( 'event.assigned' ) );
    Event::listen( 'rbac.user.role_removed', $record( 'event.removed' ) );
    addAction( 'ap.rbac.role.assigned', $record( 'hook.assigned' ) );
    addAction( 'ap.rbac.role.revoked', $record( 'hook.revoked' ) );
} );

afterEach( function (): void {
    Action::removeAll( 'ap.rbac.role.assigned' );
    Action::removeAll( 'ap.rbac.role.revoked' );
} );

it( 'announces an assignment made by the command once', function ( string $model ): void {
    config()->set( 'auth.providers.users.model', $model );

    $user = $model::create( ['name' => 'Test', 'email' => 'test@example.com'] );
    $role = Role::create( ['name' => 'admin'] );

    foreach ( [1, 2] as $run ) {
        $this->artisan( 'user:assign-role', ['user' => 'test@example.com', 'role' => 'admin'] )
            ->expectsOutput( 'Role `admin` assigned to user `Test` successfully.' )
            ->assertExitCode( 0 );
    }

    expect( $user->roles()->count() )->toBe( 1 );
    expect( $this->fired )->toBe( [
        ['event.assigned', $model, $user->id, $role->id],
        ['hook.assigned', $model, $user->id, $role->id],
    ] );
} )->with( ['with traits' => TestUser::class, 'without traits' => PlainUser::class] );

it( 'announces a removal made by the command once', function ( string $model ): void {
    config()->set( 'auth.providers.users.model', $model );

    $user = $model::create( ['name' => 'Test', 'email' => 'test@example.com'] );
    $role = Role::create( ['name' => 'admin'] );
    $user->roles()->attach( $role );

    foreach ( [1, 2] as $run ) {
        $this->artisan( 'user:revoke-role', ['user' => 'test@example.com', 'role' => 'admin'] )
            ->expectsOutput( 'Role `admin` revoked from user `Test` successfully.' )
            ->assertExitCode( 0 );
    }

    expect( $user->roles()->count() )->toBe( 0 );
    expect( $this->fired )->toBe( [
        ['event.removed', $model, $user->id, $role->id],
        ['hook.revoked', $model, $user->id, $role->id],
    ] );
} )->with( ['with traits' => TestUser::class, 'without traits' => PlainUser::class] );

it( 'announces nothing when the user or role is not found', function (): void {
    TestUser::create( ['name' => 'Test', 'email' => 'test@example.com'] );
    Role::create( ['name' => 'admin'] );

    foreach ( ['user:assign-role', 'user:revoke-role'] as $command ) {
        $this->artisan( $command, ['user' => 'nobody@example.com', 'role' => 'admin'] )->assertExitCode( 1 );
        $this->artisan( $command, ['user' => 'test@example.com', 'role' => 'ghost'] )->assertExitCode( 1 );
    }

    expect( $this->fired )->toBe( [] );
} );

it( 'lets listeners see the new permissions', function (): void {
    $user = TestUser::create( ['name' => 'Test', 'email' => 'test@example.com'] );
    $role = Role::create( ['name' => 'admin'] );
    $role->permissions()->attach( Permission::create( ['name' => 'publish'] ) );

    $seen = [];
    Event::listen( ['rbac.user.role_assigned', 'rbac.user.role_removed'], function () use ( &$seen, $user ): void {
        $seen[] = TestUser::find( $user->id )->can( 'publish' );
    } );

    expect( $user->can( 'publish' ) )->toBeFalse();

    $this->artisan( 'user:assign-role', ['user' => (string) $user->id, 'role' => 'admin'] )->assertExitCode( 0 );
    $this->artisan( 'user:revoke-role', ['user' => (string) $user->id, 'role' => 'admin'] )->assertExitCode( 0 );

    expect( $seen )->toBe( [true, false] );
} );
