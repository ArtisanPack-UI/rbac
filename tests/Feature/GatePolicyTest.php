<?php

declare( strict_types=1 );

use ArtisanPackUI\Rbac\Models\Permission;
use ArtisanPackUI\Rbac\Models\Role;
use Illuminate\Support\Facades\Gate;
use Tests\Models\Article;
use Tests\Models\TestUser;
use Tests\Policies\ArticlePolicy;
use Tests\Policies\ArticlePolicyWithBefore;

/**
 * Create a user who holds the given permissions through a role.
 */
function userHolding( string $email, string ...$permissions ): TestUser
{
    $user = TestUser::create( ['name' => 'Test', 'email' => $email] );
    $role = Role::create( ['name' => 'role-of-' . $email] );

    foreach ( $permissions as $permission ) {
        $role->permissions()->attach( Permission::firstOrCreate( ['name' => $permission] ) );
    }

    $user->roles()->attach( $role );

    return $user;
}

it( 'leaves a record check to the policy method of the same name', function (): void {
    Gate::policy( Article::class, ArticlePolicy::class );

    $user   = userHolding( 'holder@example.com', 'update' );
    $own    = new Article( ['user_id' => $user->id] );
    $others = new Article( ['user_id' => $user->id + 1] );

    expect( $user->can( 'update', $own ) )->toBeTrue();
    expect( $user->can( 'update', $others ) )->toBeFalse();
    expect( $user->can( 'update', [$others, 'extra'] ) )->toBeFalse();
    expect( Gate::forUser( $user )->allows( 'update', $others ) )->toBeFalse();
} );

it( 'lets the policy allow a user who does not hold the permission', function (): void {
    Gate::policy( Article::class, ArticlePolicy::class );
    Permission::create( ['name' => 'update'] );

    $user = userHolding( 'author@example.com' );

    expect( $user->can( 'update', new Article( ['user_id' => $user->id] ) ) )->toBeTrue();
} );

it( 'maps dashed abilities to camel case policy methods', function (): void {
    Gate::policy( Article::class, ArticlePolicy::class );

    $user   = userHolding( 'holder@example.com', 'force-delete' );
    $others = new Article( ['user_id' => $user->id + 1] );

    expect( $user->can( 'force-delete', $others ) )->toBeFalse();
    expect( $user->can( 'force-delete' ) )->toBeTrue();
} );

it( 'leaves class-string checks to the policy', function (): void {
    Gate::policy( Article::class, ArticlePolicy::class );

    $holder = userHolding( 'holder@example.com', 'create' );
    $author = userHolding( 'author@example.com' );

    expect( $holder->can( 'create', Article::class ) )->toBeFalse();
    expect( $author->can( 'create', Article::class ) )->toBeTrue();
} );

it( 'respects the before method of the policy', function (): void {
    Gate::policy( Article::class, ArticlePolicyWithBefore::class );

    $user = userHolding( 'author@example.com', 'update' );

    expect( $user->can( 'update', new Article( ['user_id' => $user->id] ) ) )->toBeFalse();
} );

it( 'finds policies through name guessing and through a parent class', function (): void {
    $user   = userHolding( 'holder@example.com', 'update' );
    $others = new Article( ['user_id' => $user->id + 1] );

    // Tests\Models\Article resolves to Tests\Policies\ArticlePolicy.
    expect( $user->can( 'update', $others ) )->toBeFalse();

    $child = new class( ['user_id' => $user->id + 1] ) extends Article {
    };

    expect( $user->can( 'update', $child ) )->toBeTrue();

    Gate::policy( Article::class, ArticlePolicy::class );

    expect( $user->can( 'update', $child ) )->toBeFalse();
} );

it( 'answers from permissions when no policy method covers the ability', function (): void {
    Gate::policy( Article::class, ArticlePolicyWithBefore::class );

    $holder  = userHolding( 'holder@example.com', 'publish', 'update' );
    $author  = userHolding( 'author@example.com', 'publish' );
    $other   = userHolding( 'other@example.com' );
    $article = new Article( ['user_id' => 0] );

    // The policy has no `publish` method, so Laravel would not consult it,
    // not even its `before` method.
    expect( $holder->can( 'publish', $article ) )->toBeTrue();
    expect( $author->can( 'publish', $article ) )->toBeTrue();
    expect( $other->can( 'publish', $article ) )->toBeFalse();

    // No argument, an argument without a policy, and arguments that are not
    // classes at all.
    expect( $holder->can( 'update' ) )->toBeTrue();
    expect( $other->can( 'update' ) )->toBeFalse();
    expect( $holder->can( 'update', $holder ) )->toBeTrue();
    expect( $other->can( 'update', $holder ) )->toBeFalse();
    expect( $holder->can( 'update', 'not-a-class' ) )->toBeTrue();
    expect( $holder->can( 'update', [42] ) )->toBeTrue();
    expect( $holder->can( 'update', [null, $article] ) )->toBeTrue();
} );

it( 'keeps denying a missing permission ahead of a defined gate', function (): void {
    Gate::define( 'export', fn () => true );
    Permission::create( ['name' => 'export'] );

    $user = userHolding( 'other@example.com' );

    expect( $user->can( 'export' ) )->toBeFalse();
    expect( $user->can( 'export', new Article ) )->toBeFalse();
} );
