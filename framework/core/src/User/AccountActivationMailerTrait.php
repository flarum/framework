<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User;

use Flarum\Mail\Job\SendInformationalEmailJob;
use Illuminate\Support\Arr;

trait AccountActivationMailerTrait
{
    protected function generateToken(User $user, string $email): EmailToken
    {
        $token = EmailToken::generate($email, $user->id);
        $token->save();

        return $token;
    }

    /**
     * Get the data that should be made available to email templates.
     */
    protected function getEmailData(User $user, #[\SensitiveParameter] EmailToken $token): array
    {
        $previousLocale = $this->translator->getLocale();
        $this->translator->setLocale($user->getPreference('locale') ?? $this->settings->get('default_locale'));

        try {
            return [
                'username' => $user->display_name,
                'url' => $this->url->to('forum')->route('confirmEmail', ['token' => $token->token]),
                'forum' => $this->settings->get('forum_title')
            ];
        } finally {
            $this->translator->setLocale($previousLocale);
        }
    }

    protected function sendConfirmationEmail(User $user, array $data): void
    {
        $locale = $user->getPreference('locale') ?? $this->settings->get('default_locale');
        $previousLocale = $this->translator->getLocale();
        $this->translator->setLocale($locale);

        try {
            $body = $this->translator->trans('core.email.activate_account.body', $data);
            $subject = $this->translator->trans('core.email.activate_account.subject');
        } finally {
            $this->translator->setLocale($previousLocale);
        }

        $this->queue->push(new SendInformationalEmailJob(
            email: $user->email,
            displayName: Arr::get($data, 'username'),
            subject: $subject,
            body: $body,
            forumTitle: Arr::get($data, 'forum'),
            locale: $locale,
        ));
    }
}
