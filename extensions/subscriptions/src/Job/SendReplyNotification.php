<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Subscriptions\Job;

use Carbon\Carbon;
use Flarum\Notification\NotificationSyncer;
use Flarum\Post\Post;
use Flarum\Queue\AbstractJob;
use Flarum\Subscriptions\Notification\NewPostBlueprint;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

class SendReplyNotification extends AbstractJob
{
    // Not promoted: jobs queued before these existed come back without running
    // the constructor, and need the defaults.
    protected bool $wasHeld = false;
    protected ?int $queuedAt = null;

    /**
     * @param int|null $lastPostNumber The number of the last public reply when this one
     *     appeared, which may be this one's own. Null if this one isn't public: then it
     *     only notifies followers who want every reply.
     * @param bool $wasHeld Whether this one was held for approval, and has just been approved.
     */
    public function __construct(
        protected Post $post,
        protected ?int $lastPostNumber,
        bool $wasHeld = false
    ) {
        parent::__construct();

        $this->wasHeld = $wasHeld;
        $this->queuedAt = Carbon::now()->getTimestamp();
    }

    public function handle(NotificationSyncer $notifications): void
    {
        $post = $this->post;
        $discussion = $post->discussion;

        // Hidden or approved while this job waited. An approval has its own job,
        // and syncing fewer recipients here would withdraw what that one sent.
        $isPublic = ! $post->is_private && ! $post->hidden_at;
        if ($isPublic !== ($this->lastPostNumber !== null)) {
            return;
        }

        $usersToNotify = [];

        // Looked up again, as that reply may have been hidden since.
        $previousNumber = $this->lastPostNumber === null ? null : (int) $discussion->comments()
            ->whereKeyNot($post->id)
            ->where('number', '<=', $this->lastPostNumber)
            ->orderByDesc('number')
            ->value('number');

        $followers = $discussion->readers()
            ->select('users.id', 'users.preferences', 'discussion_user.last_read_post_number', 'discussion_user.last_read_at')
            ->withCasts(['last_read_at' => 'datetime'])
            ->where('users.id', '!=', $post->user_id)
            ->where('discussion_user.subscription', 'follow');

        $followers->chunk(150, function (Collection $followers) use (&$usersToNotify, $previousNumber, $post): void {
            $allUnreadUsers = [];
            $firstUnreadUsers = [];
            $readPastIds = [];

            /**
             * @var \Flarum\User\User $user
             */
            foreach ($followers as $user) {
                $notifyForAll = $user->getPreference('flarum-subscriptions.notify_for_all_posts', false);

                if ($notifyForAll) {
                    $allUnreadUsers[] = $user;
                }
                // Only notify if this is the user's next new post to read
                elseif ($previousNumber !== null
                    && $user->last_read_post_number !== null
                    && $user->last_read_post_number >= $previousNumber
                    && ! $this->hasRead($user)) {
                    $firstUnreadUsers[] = $user;

                    if ($user->last_read_post_number >= $post->number) {
                        $readPastIds[] = $user->id;
                    }
                }
            }

            $userIdsToNotify = Arr::pluck(array_merge($allUnreadUsers, $firstUnreadUsers), 'id');
            $users = User::query()->whereIn('id', $userIdsToNotify)->get();

            // Those who can approve the reply were able to read it while it was held.
            if ($this->wasHeld && $readPastIds) {
                $users = $users->load('groups')->reject(
                    fn (User $user): bool => in_array($user->id, $readPastIds) && $user->can('approve', $post)
                );
            }

            $usersToNotify = array_merge($usersToNotify, $users->all());
        });

        $notifications->sync(
            new NewPostBlueprint($post),
            $usersToNotify
        );
    }

    /**
     * A read position past the post's number isn't enough: the post may have
     * been held for approval when the user read on, or have taken the number of
     * a deleted event post. An edited post may have been public before it was
     * held, so there the position is all there is to go by.
     */
    protected function hasRead(User $user): bool
    {
        return $user->last_read_post_number >= $this->post->number
            && ($this->queuedAt === null
                || $this->post->edited_at !== null
                || $user->getAttribute('last_read_at')?->getTimestamp() >= $this->queuedAt);
    }
}
