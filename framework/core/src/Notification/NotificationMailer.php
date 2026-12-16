<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification;

use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Mail\Message;
use Illuminate\Support\Arr;

class NotificationMailer
{
    public function __construct(
        protected Mailer $mailer,
        protected TranslatorInterface $translator,
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
        protected Factory $view,
    ) {
    }

    public function send(MailableInterface&BlueprintInterface $blueprint, User $user): void
    {
        // Queued recipients are restored when the worker picks up the job.
        if ($this->settings->get('mail_suppress_bounced') && $user->hasBouncedEmail()) {
            return;
        }

        // Ensure that notifications are delivered to the user in their default language, if they've selected one.
        $previousLocale = $this->translator->getLocale();
        $this->translator->setLocale($user->getPreference('locale') ?? $this->settings->get('default_locale'));

        try {
            // Generate and save the unsubscribe token:
            $unsubscribeRecord = $this->generateUnsubscribeToken($user->id, $blueprint::getType());
            $unsubscribeRecord->save();

            $unsubscribeLink = $this->url->to('forum')->route('notifications.unsubscribe', ['userId' => $user->id, 'token' => $unsubscribeRecord->token]);
            $settingsLink = $this->url->to('forum')->route('settings');
            $type = $blueprint::getType();
            $typeKey = "core.email.notification.types.$type";
            $typeName = $this->translator->trans($typeKey);
            // The translator returns the key itself when no name has been defined for this type.
            $typeName = $typeName === $typeKey ? null : $typeName;
            $forumTitle = $this->settings->get('forum_title');
            $username = $user->display_name;
            $userEmail = $user->email;
            // Pass an explicit title so the body heading can't inherit a stale `title`
            // left on the shared (singleton) view factory by an earlier email — e.g. a
            // password reset's "Reset Your Password". See flarum/framework#4767.
            $title = $this->translator->trans('core.email.notification.default_title');

            $data = compact('blueprint', 'user', 'unsubscribeLink', 'settingsLink', 'type', 'typeName', 'forumTitle', 'username', 'userEmail', 'title');

            $this->view->share($data);

            $this->mailer->send(
                $this->getEmailViews($blueprint),
                $data,
                function (Message $message) use ($blueprint, $user) {
                    $message->to($user->email, $user->display_name)
                            ->subject($blueprint->getEmailSubject($this->translator));
                }
            );
        } finally {
            $this->translator->setLocale($previousLocale);
        }
    }

    protected function generateUnsubscribeToken(int $userId, string $emailType): UnsubscribeToken
    {
        return UnsubscribeToken::generate($userId, $emailType);
    }

    /**
     * Retrieves the email views from the blueprint, and enforces that both a
     * plain text and HTML view are provided.
     *
     * @param MailableInterface&BlueprintInterface $blueprint
     * @return array{
     *     text: string,
     *     html: string
     * }
     */
    protected function getEmailViews(MailableInterface&BlueprintInterface $blueprint): array
    {
        $views = $blueprint->getEmailViews();

        // check that both text and html views are provided
        if (! Arr::has($views, ['text', 'html'])) {
            throw new \InvalidArgumentException('Both text and html views must be provided to send an email notification of type'.$blueprint::getType().'.');
        }

        return $views;
    }
}
