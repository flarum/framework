<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification\Blueprint;

use Illuminate\Database\Query\Builder;

/**
 * Implements AboutPostInterface for notifications whose subject is the post.
 */
trait AboutSubjectPost
{
    public static function matchPost(Builder $posts): void
    {
        $posts->whereColumn('posts.id', 'notifications.subject_id');
    }
}
