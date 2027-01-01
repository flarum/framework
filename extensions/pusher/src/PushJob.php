<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher;

use Flarum\Pusher\Middleware\ContainInlineFailures;
use Flarum\Pusher\Middleware\SkipWithoutCredentials;
use Flarum\Queue\AbstractJob;

abstract class PushJob extends AbstractJob
{
    /**
     * Without a queue worker this would otherwise run, and wait on Pusher,
     * inside the transaction that saves a new discussion.
     *
     * @var bool|null
     */
    public $afterCommit = true;

    /**
     * @return class-string[]
     */
    public function middleware(): array
    {
        return [SkipWithoutCredentials::class, ContainInlineFailures::class];
    }
}
