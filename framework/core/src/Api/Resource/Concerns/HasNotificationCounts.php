<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource\Concerns;

use Closure;
use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\User\User;

/**
 * For endpoints that read posts: that also reads the notifications about them,
 * and the client has no other way to learn its new counts.
 */
trait HasNotificationCounts
{
    /**
     * @return Schema\Attribute[]
     */
    protected function notificationCounts(bool|Closure $visible = true): array
    {
        return [
            Schema\Integer::make('unreadNotificationCount')
                ->visible($visible)
                ->get(fn (object $model, ?Context $context = null): int => $this->notificationCountsActor($context ?? $model)->getUnreadNotificationCount()),
            Schema\Integer::make('newNotificationCount')
                ->visible($visible)
                ->get(fn (object $model, ?Context $context = null): int => $this->notificationCountsActor($context ?? $model)->getNewNotificationCount()),
        ];
    }

    /**
     * An endpoint that creates its model passes meta fields the context alone.
     */
    protected function notificationCountsActor(object $context): User
    {
        /** @var Context $context */
        return $context->getActor();
    }
}
