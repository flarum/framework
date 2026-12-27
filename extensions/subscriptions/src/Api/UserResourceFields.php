<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Subscriptions\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;

class UserResourceFields
{
    public function __invoke(): array
    {
        return [
            Schema\Str::make('subscription')
                ->description('Your subscription: follow (notified of replies), ignore (hidden from lists, no notifications) or null. Writable on update.')
                ->writable(fn (Discussion $discussion, Context $context): bool => $context->updating())
                ->nullable()
                ->get(fn (Discussion $discussion) => $discussion->state?->subscription)
                ->set(function (Discussion $discussion, ?string $subscription, Context $context): void {
                    $actor = $context->getActor();

                    if (! in_array($subscription, ['follow', 'ignore'])) {
                        $subscription = null;
                    }

                    // Load the state only once the discussion is saved: an earlier callback,
                    // such as lastReadPostNumber's, may create the row first.
                    $discussion->afterSave(function (Discussion $discussion) use ($actor, $subscription): void {
                        $state = $discussion->stateFor($actor);
                        $state->subscription = $subscription;
                        $state->save();
                    });
                }),
        ];
    }
}
