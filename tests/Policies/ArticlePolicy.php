<?php

declare( strict_types=1 );

namespace Tests\Policies;

use Tests\Models\Article;
use Tests\Models\TestUser;

/**
 * Ownership policy used by the Gate tests.
 */
class ArticlePolicy
{
    public function create( TestUser $user ): bool
    {
        return 'author@example.com' === $user->email;
    }

    public function update( TestUser $user, Article $article ): bool
    {
        return $user->id === $article->user_id;
    }

    public function forceDelete( TestUser $user, Article $article ): bool
    {
        return $user->id === $article->user_id;
    }
}
