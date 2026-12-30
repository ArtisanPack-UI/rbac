<?php

declare( strict_types=1 );

namespace Tests\Policies;

use Tests\Models\TestUser;

/**
 * Article policy whose `before` method decides for one user.
 */
class ArticlePolicyWithBefore extends ArticlePolicy
{
    public function before( TestUser $user, string $ability ): ?bool
    {
        return 'author@example.com' === $user->email ? false : null;
    }
}
