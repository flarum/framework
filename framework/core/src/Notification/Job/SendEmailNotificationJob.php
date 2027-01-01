<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification\Job;

use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Notification\NotificationMailer;
use Flarum\Notification\NotificationSyncer;
use Flarum\Queue\AbstractJob;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Throwable;

class SendEmailNotificationJob extends AbstractJob
{
    public function __construct(
        private readonly MailableInterface&BlueprintInterface $blueprint,
        private readonly User $recipient
    ) {
        parent::__construct();
    }

    public function handle(NotificationMailer $mailer, CacheRepository $cache): void
    {
        // Since this was queued, the recipient may have lost access to what the
        // notification is about. The blueprint holds it as it was then.
        $recipients = NotificationSyncer::filterRecipients($this->blueprint, [$this->recipient]);

        if (! in_array($this->recipient->id, array_map(fn (User $user): int => $user->id, $recipients), true)) {
            return;
        }

        // NotificationSyncer::sync() may queue the same email twice in quick
        // succession (#4622), e.g. for Posted and then Revised. The first job
        // to take the lock sends it, and keeps the lock until it expires so
        // that later duplicates send nothing.
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            // Cache store doesn't support locks (custom driver). Fall back
            // to non-atomic send — the worst case is a duplicate email,
            // same as before this fix.
            $mailer->send($this->blueprint, $this->recipient);

            return;
        }

        // Key the lock on the notification's identity — its subject and data,
        // not just its type — so that only genuinely duplicate jobs are
        // suppressed. Keying on type alone silently dropped a legitimate second
        // notification of the same type to the same user within the TTL (e.g. a
        // GDPR erasure request made, cancelled, then made again).
        $lock = $this->lock($store);

        // A retry has the same UUID as its earlier attempts, so release() frees
        // a lock one of them left when its worker was killed or timed out. It
        // leaves another job's lock alone.
        if (! $lock->get() && ! ($lock->release() && $this->lock($store)->get())) {
            return;
        }

        try {
            $mailer->send($this->blueprint, $this->recipient);
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }
    }

    protected function lock(LockProvider $store): Lock
    {
        return $store->lock($this->lockKey(), 600, $this->job?->uuid());
    }

    /**
     * A lock key identifying this exact notification for this recipient. Two
     * jobs share it only when they represent the same notification — same type,
     * sender, subject and data — so a repeat of the same event is deduplicated
     * while a distinct notification of the same type still sends.
     */
    private function lockKey(): string
    {
        $subject = $this->blueprint->getSubject();
        $data = $this->blueprint->getData();

        $identity = implode(':', [
            $this->blueprint::getType(),
            ($fromUser = $this->blueprint->getFromUser()) ? $fromUser->id : '',
            $subject ? $subject->getKey() : '',
            $data === null ? '' : md5(json_encode($data)),
        ]);

        return sprintf(
            'flarum.notification.email-sent:%s:%d',
            md5($identity),
            $this->recipient->id
        );
    }
}
