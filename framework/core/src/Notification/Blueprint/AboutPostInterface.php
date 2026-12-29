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
 * A notification that tells the user about a post, and so is read once they
 * have read that post in its discussion.
 *
 * Leave it off types the post itself doesn't tell the user about, such as
 * someone liking it.
 */
interface AboutPostInterface extends BlueprintInterface
{
    /**
     * Constrain a query on `posts` to the post a row of `notifications` is
     * about. It runs as a subquery for each notification of this type, so
     * compare with the columns of `notifications`; `Notification::dataInteger()`
     * reads a number from its `data`. Compare the post's ID, or its discussion
     * and number, with plain equalities, which can use an index.
     */
    public static function matchPost(Builder $posts): void;
}
