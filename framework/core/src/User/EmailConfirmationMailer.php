<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User;

use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\Job\SendInformationalEmailJob;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Event\EmailChangeRequested;
use Flarum\User\Exception\NotAuthenticatedException;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Support\Arr;

class EmailConfirmationMailer
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Queue $queue,
        protected UrlGenerator $url,
        protected TranslatorInterface $translator
    ) {
    }

    public function handle(EmailChangeRequested $event): void
    {
        $email = $event->email;

        $locale = $event->user->getPreference('locale') ?? $this->settings->get('default_locale');
        $previousLocale = $this->translator->getLocale();
        $this->translator->setLocale($locale);

        try {
            $data = $this->getEmailData($event->user, $email);
            $body = $this->translator->trans('core.email.confirm_email.body', $data);
            $subject = $this->translator->trans('core.email.confirm_email.subject');
        } finally {
            $this->translator->setLocale($previousLocale);
        }

        $this->queue->push(new SendInformationalEmailJob(
            email: $email,
            displayName: Arr::get($data, 'username'),
            subject: $subject,
            body: $body,
            forumTitle: Arr::get($data, 'forum'),
            locale: $locale,
        ));
    }

    protected function generateToken(User $user, string $email): EmailToken
    {
        return $user->withCredentialsLock(function (?User $current) use ($user, $email): EmailToken {
            // The change was authorized with the password, which may have been replaced since.
            if ($current?->getAttribute('password') !== $user->getAttribute('password')) {
                throw new NotAuthenticatedException;
            }

            $token = EmailToken::generate($email, $user->id);
            $token->save();

            return $token;
        });
    }

    protected function getEmailData(User $user, string $email): array
    {
        $token = $this->generateToken($user, $email);

        return [
            'username' => $user->display_name,
            'url' => $this->url->to('forum')->route('confirmEmail', ['token' => $token->token]),
            'forum' => $this->settings->get('forum_title')
        ];
    }
}
