<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher;

use Flarum\Extension\ExtensionManager;
use Flarum\Post\Post;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Support\Str;
use Pusher\Pusher;

class SendNewPostJob extends PushJob
{
    /** The most channels Pusher accepts in one trigger. */
    protected const CHANNELS_PER_TRIGGER = 100;

    public function __construct(
        #[WithoutRelations]
        protected readonly Post $post
    ) {
        parent::__construct();
    }

    public function handle(Pusher $pusher, ExtensionManager $extensions): void
    {
        $channels = $this->post->isVisibleTo(new Guest) ? ['public'] : $this->privateChannels($pusher);

        if (! $channels) {
            return;
        }

        $discussion = $this->post->discussion;
        $tags = $extensions->isEnabled('flarum-tags') ? $discussion->tags : null;

        foreach (array_chunk($channels, static::CHANNELS_PER_TRIGGER) as $chunk) {
            $pusher->trigger($chunk, 'newPost', [
                'postId' => $this->post->id,
                'discussionId' => $discussion->id,
                'tagIds' => $tags?->pluck('id'),
            ]);
        }
    }

    /**
     * The channels of the connected members who can see the post.
     *
     * @return string[]
     */
    protected function privateChannels(Pusher $pusher): array
    {
        $response = $pusher->getChannels([
            'filter_by_prefix' => 'private-user'
        ]);

        $userIds = array_map(fn (string $name): int => (int) Str::after($name, 'private-user'), array_keys($response->channels));

        return User::query()->with('groups')->findMany($userIds)
            ->filter(fn (User $user): bool => $this->post->isVisibleTo($user))
            ->map(fn (User $user): string => 'private-user'.$user->id)
            ->values()
            ->all();
    }
}
