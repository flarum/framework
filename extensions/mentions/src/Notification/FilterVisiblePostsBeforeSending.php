<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Notification;

use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\User\User;

class FilterVisiblePostsBeforeSending
{
    /**
     * @param User[] $recipients
     * @return User[]
     */
    public function __invoke(BlueprintInterface $blueprint, array $recipients): array
    {
        $posts = match (true) {
            // Its email also names the discussion the recipient's own post is in.
            $blueprint instanceof PostMentionedBlueprint => [$blueprint->reply, $blueprint->post],
            $blueprint instanceof UserMentionedBlueprint,
            $blueprint instanceof GroupMentionedBlueprint => [$blueprint->post],
            default => [],
        };

        foreach ($posts as $post) {
            $recipients = array_filter($recipients, fn (User $recipient): bool => $post->isVisibleTo($recipient));
        }

        return array_values($recipients);
    }
}
