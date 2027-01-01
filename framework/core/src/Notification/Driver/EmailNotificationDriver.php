<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification\Driver;

use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Job\SendEmailNotificationJob;
use Flarum\Notification\MailableInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use ReflectionClass;

readonly class EmailNotificationDriver implements NotificationDriverInterface
{
    public function __construct(
        private Container $container,
        private SettingsRepositoryInterface $settings,
    ) {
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

        foreach ($recipients as $user) {
            if ($suppressBounced && $user->hasBouncedEmail()) {
                continue;
            }

            if ($user->shouldEmail($blueprint::getType())) {
                $queue->push(new SendEmailNotificationJob($blueprint, $user));
            }
        }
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
