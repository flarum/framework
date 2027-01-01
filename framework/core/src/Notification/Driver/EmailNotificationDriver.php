<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification\Driver;

use Carbon\Carbon;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Job\SendEmailNotificationJob;
use Flarum\Notification\MailableInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use PDOException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

readonly class EmailNotificationDriver implements NotificationDriverInterface
{
    private FailingEmails $failing;

    public function __construct(
        private Container $container,
        private SettingsRepositoryInterface $settings,
    ) {
        $this->failing = new FailingEmails();
    }

    public function send(BlueprintInterface $blueprint, array $users): void
    {
        if ($blueprint instanceof MailableInterface) {
            $this->mailNotifications($blueprint, $users);
        }
    }

    /**
     * Mail a notification to a list of users.
     *
     * @param User[] $recipients
     */
    protected function mailNotifications(MailableInterface&BlueprintInterface $blueprint, array $recipients): void
    {
        // Looked up here to keep the constructor's signature.
        /** @var Queue $queue */
        $queue = $this->container->make(Queue::class);

        $suppressBounced = (bool) $this->settings->get('mail_suppress_bounced');

        $skipped = 0;

        foreach ($recipients as $user) {
            if ($suppressBounced && $user->hasBouncedEmail()) {
                continue;
            }

            if (! $user->shouldEmail($blueprint::getType())) {
                continue;
            }

            if ($this->failing->shouldGiveUp()) {
                $skipped++;

                continue;
            }

            $startedAt = Carbon::now();

            try {
                $queue->push(new SendEmailNotificationJob($blueprint, $user));
            } catch (Throwable $e) {
                // The sync queue sends the email here, within the action it is
                // about, which must not fail with it.
                if (! $queue instanceof SyncQueue || $this->isQueryFailure($e)) {
                    throw $e;
                }

                $this->failing->record($startedAt);

                $this->log(sprintf('The "%s" notification email to user #%d could not be sent: %s', $blueprint::getType(), $user->id, $e->getMessage()));
            }
        }

        if ($skipped > 0) {
            $this->log(sprintf('The mail server took too long to fail, so %d more "%s" notification emails were not sent.', $skipped, $blueprint::getType()));
        }
    }

    /**
     * A failed query may have ended the transaction that the action runs in.
     * Email views wrap it in a ViewException each.
     */
    private function isQueryFailure(Throwable $e): bool
    {
        do {
            if ($e instanceof PDOException) {
                return true;
            }
        } while ($e = $e->getPrevious());

        return false;
    }

    private function log(string $message): void
    {
        $this->container->make(LoggerInterface::class)->error($message);
    }

    public function registerType(string $blueprintClass, array $driversEnabledByDefault): void
    {
        if ((new ReflectionClass($blueprintClass))->implementsInterface(MailableInterface::class)) {
            User::registerPreference(
                User::getNotificationPreferenceKey($blueprintClass::getType(), 'email'),
                boolval(...),
                in_array('email', $driversEnabledByDefault)
            );
        }
    }
}
