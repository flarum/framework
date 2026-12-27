<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Job;

use Carbon\Carbon;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\Job\SendInformationalEmailJob;
use Flarum\Queue\AbstractJob;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\PasswordToken;
use Flarum\User\Throttler\PasswordResetThrottler;
use Flarum\User\User;
use Flarum\User\UserRepository;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Support\Arr;
use Throwable;

class RequestPasswordResetJob extends AbstractJob
{
    public function __construct(
        protected string $email
    ) {
        parent::__construct();
    }

    public function handle(
        SettingsRepositoryInterface $settings,
        UrlGenerator $url,
        TranslatorInterface $translator,
        UserRepository $users,
        Queue $queue
    ): void {
        // 3.0 decides how a reset treats an address that several accounts use (flarum/framework#4426).
        $user = $users->findAllByEmail($this->email)->first();

        if (! $user) {
            return;
        }

        // The throttler can't see which account an address matches: the database may match
        // spellings it counts apart, and requests may come from many IP addresses.
        if (PasswordToken::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>', Carbon::now()->subSeconds(PasswordResetThrottler::$timeout))
            ->exists()) {
            return;
        }

        PasswordToken::where('user_id', $user->id)->delete();

        $token = PasswordToken::generate($user->id);
        $token->save();

        try {
            $this->sendEmail($user, $token, $settings, $url, $translator, $queue);
        } catch (Throwable $e) {
            // Otherwise the check above would swallow a retry with no email sent.
            $token->delete();

            throw $e;
        }
    }

    protected function sendEmail(
        User $user,
        PasswordToken $token,
        SettingsRepositoryInterface $settings,
        UrlGenerator $url,
        TranslatorInterface $translator,
        Queue $queue
    ): void {
        $locale = $user->getPreference('locale') ?? $settings->get('default_locale');
        $previousLocale = $translator->getLocale();
        $translator->setLocale($locale);

        try {
            $data = [
                'username' => $user->display_name,
                'url' => $url->to('forum')->route('resetPassword', ['token' => $token->token]),
                'forum' => $settings->get('forum_title'),
            ];

            $body = $translator->trans('core.email.reset_password.body', $data);
            $subject = $translator->trans('core.email.reset_password.subject');
        } finally {
            $translator->setLocale($previousLocale);
        }

        $queue->push(new SendInformationalEmailJob(
            email: $user->email,
            displayName: Arr::get($data, 'username'),
            subject: $subject,
            body: $body,
            forumTitle: Arr::get($data, 'forum'),
            bodyTitle: $subject,
            locale: $locale,
        ));
    }
}
