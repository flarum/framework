<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Jobs;

use Flarum\Gdpr\Events\Exported;
use Flarum\Gdpr\Events\Exporting;
use Flarum\Gdpr\Exporter;
use Flarum\Gdpr\Models\Export;
use Flarum\Gdpr\Notifications\ExportAvailableBlueprint;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\Job\SendInformationalEmailJob;
use Flarum\Notification\NotificationSyncer;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Psr\Log\LoggerInterface;
use Throwable;

class ExportJob extends GdprJob
{
    public function __construct(private User $user, private User $actor)
    {
        parent::__construct();
    }

    public function handle(
        Exporter $exporter,
        NotificationSyncer $notifications,
        Dispatcher $events,
        Queue $queue,
        SettingsRepositoryInterface $settings,
        TranslatorInterface $translator,
        LoggerInterface $logger
    ): void {
        $events->dispatch(new Exporting($this->user, $this->actor));

        $export = $exporter->export($this->user, $this->actor);

        $events->dispatch(new Exported($this->user, $this->actor));

        // Before notifying the actor, so that failing to email them can't keep
        // this from the user.
        if ($this->user->isNot($this->actor)) {
            try {
                $this->informUser($queue, $settings, $translator);
            } catch (Throwable $e) {
                $logger->error(
                    sprintf('Could not email user #%d about the export of their data: %s', $this->user->id, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }

        $this->notify($export, $notifications);
    }

    public function notify(Export $export, NotificationSyncer $notifications): void
    {
        $notifications->sync(
            new ExportAvailableBlueprint($export),
            [$this->actor]
        );
    }

    /**
     * Not a notification, so that it can't be turned off in the preferences.
     */
    protected function informUser(Queue $queue, SettingsRepositoryInterface $settings, TranslatorInterface $translator): void
    {
        // The exporter clears columns on $this->user, which may hold the display name.
        $user = $this->user->fresh();

        if (! $user || $user->anonymized || ($settings->get('mail_suppress_bounced') && $user->hasBouncedEmail())) {
            return;
        }

        $locale = $user->getPreference('locale') ?? $settings->get('default_locale');
        $forumTitle = $settings->get('forum_title');
        $previousLocale = $translator->getLocale();
        $translator->setLocale($locale);

        try {
            $subject = $translator->trans('flarum-gdpr.email.exported_by_other.subject');
            $body = $translator->trans('flarum-gdpr.email.exported_by_other.body', [
                'username' => $user->username,
                'forum' => $forumTitle,
            ]);
        } finally {
            $translator->setLocale($previousLocale);
        }

        $queue->push(new SendInformationalEmailJob(
            email: $user->email,
            displayName: $user->display_name,
            subject: $subject,
            body: $body,
            forumTitle: $forumTitle,
            bodyTitle: $subject,
            locale: $locale,
        ));
    }
}
