<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Jobs;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Notifications\ErasureCompletedBlueprint;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;
use Illuminate\Mail\Message;
use RuntimeException;
use Throwable;

class ErasureJob extends GdprJob
{
    protected Builder $schema;
    protected TranslatorInterface $translator;
    protected Factory $filesystemFactory;
    protected SettingsRepositoryInterface $settings;
    protected UrlGenerator $url;

    public function __construct(private ErasureRequest $erasureRequest)
    {
        parent::__construct();
    }

    public function handle(
        ConnectionInterface $connection,
        DataProcessor $processor,
        Dispatcher $events,
        Mailer $mailer,
        TranslatorInterface $translator,
        Factory $filesystemFactory,
        SettingsRepositoryInterface $settings,
        UrlGenerator $url,
        ViewFactory $view,
    ): void {
        $this->translator = $translator;
        $this->filesystemFactory = $filesystemFactory;
        $this->settings = $settings;
        $this->url = $url;

        $this->schema = $connection->getSchemaBuilder();

        $erased = false;
        $username = '';
        $email = '';
        $mode = '';
        $user = null;

        try {
            // Lock and re-read the request inside the transaction so a
            // concurrent cancellation or duplicate job cannot erase the user,
            // and any failing data type rolls back all database changes cleanly.
            $connection->transaction(function () use (
                $processor,
                $events,
                $translator,
                &$erased,
                &$username,
                &$email,
                &$mode,
                &$user
            ) {
                /** @var ErasureRequest|null $request */
                $request = ErasureRequest::query()
                    ->lockForUpdate()
                    ->find($this->erasureRequest->id);

                if (
                    ! $request
                    || $request->isCancelled()
                    || $request->processed_at !== null
                    || ! in_array($request->status, [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL], true)
                ) {
                    return;
                }

                $this->erasureRequest = $request;

                /** @var User|null $user */
                $user = User::find($request->user_id);

                // The user may have been deleted since the request was made.
                if (! $user?->exists) {
                    $this->markProcessed($request);

                    return;
                }

                // Store these props here, as they'll be erased/anonymized in a moment.
                $username = $user->getDisplayNameAttribute();
                $email = $user->email;

                $mode = $request->processed_mode;

                if (! $mode) {
                    throw new RuntimeException('Erasure request has no mode set.');
                }

                if ($this->settings->get('flarum-gdpr.allow-anonymization') === false && $mode === ErasureRequest::MODE_ANONYMIZATION) {
                    throw new ValidationException(['mode' => 'Anonymization is not enabled.']);
                }
                if ($this->settings->get('flarum-gdpr.allow-deletion') === false && $mode === ErasureRequest::MODE_DELETION) {
                    throw new ValidationException(['mode' => 'Deletion is not enabled.']);
                }

                $events->dispatch(new Erasing($request));

                // Capture the user's locale on the shared translator before
                // anonymization wipes their preferences. The completion email below
                // re-uses the same translator instance, so this carries through.
                $translator->setLocale($user->getPreference('locale') ?? $this->settings->get('default_locale'));

                $this->{$mode}($user, $processor);
                $this->markProcessed($request);

                $erased = true;
            });
        } catch (Throwable $e) {
            if ($this->job === null) {
                $this->releaseOnFailure();
            }

            throw $e;
        }

        if (! $erased) {
            return;
        }

        $this->sendUserConfirmation($mode, $username, $email, $mailer, $translator, $view);

        $events->dispatch(new Erased(
            $username,
            $email,
            $mode,
            $user,
            $this->erasureRequest
        ));
    }

    public function failed(Throwable $e): void
    {
        $this->releaseOnFailure();
    }

    private function releaseOnFailure(): void
    {
        $this->erasureRequest->releaseProcessing();
    }

    private function deletion(User $user, DataProcessor $processor): void
    {
        foreach ($processor->types() as $type => $extension) {
            (new $type($user, $this->erasureRequest, $this->filesystemFactory, $this->settings, $this->url, $this->translator))->delete();
        }
    }

    private function anonymization(User $user, DataProcessor $processor): void
    {
        foreach ($processor->types() as $type => $extension) {
            (new $type($user, $this->erasureRequest, $this->filesystemFactory, $this->settings, $this->url, $this->translator))->anonymize();
        }
    }

    private function markProcessed(ErasureRequest $request): void
    {
        $request->processed_at = Carbon::now();

        // Manual requests keep STATUS_MANUAL; requests processed through the
        // moderator or scheduled flow move from STATUS_PROCESSING to STATUS_PROCESSED.
        if ($request->status === ErasureRequest::STATUS_PROCESSING) {
            $request->status = ErasureRequest::STATUS_PROCESSED;
        }

        $request->save();
    }

    private function sendUserConfirmation(string $mode, string $username, string $email, Mailer $mailer, TranslatorInterface $translator, ViewFactory $view): void
    {
        $blueprint = new ErasureCompletedBlueprint($this->erasureRequest, $username, $mode);

        // The completion email is rendered through the shared email layout and
        // components, which read these values from the shared view scope (data
        // passed to the view does not propagate into nested Blade components).
        // Mirror what NotificationMailer / the core informational-email jobs
        // share, otherwise the layout renders with undefined $username /
        // $userEmail. See flarum/framework#4774. An explicit title also avoids
        // inheriting a stale title from an earlier email on the shared view
        // factory (see flarum/framework#4767).
        $view->share([
            'forumTitle' => $this->settings->get('forum_title'),
            'userEmail' => $email,
            'username' => $username,
            'title' => $blueprint->getEmailSubject($translator),
        ]);

        $mailer->send(
            $blueprint->getEmailViews(),
            $blueprint->getData(),
            function (Message $message) use ($username, $email, $blueprint, $translator) {
                $message->to($email, $username)
                    ->subject($blueprint->getEmailSubject($translator));
            }
        );
    }
}
