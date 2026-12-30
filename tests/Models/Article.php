<?php

declare( strict_types=1 );

namespace Tests\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Record guarded by a policy in the Gate tests. Never persisted.
 */
class Article extends Model
{
    protected $guarded = [];
}
