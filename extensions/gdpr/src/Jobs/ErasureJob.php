<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Jobs;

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
use Psr\Log\LoggerInterface;
use RuntimeException;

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
        if (! $this->erasureRequest->isProcessing()) {
            return;
        }

        $this->translator = $translator;
        $this->filesystemFactory = $filesystemFactory;
        $this->settings = $settings;
        $this->url = $url;

        $this->schema = $connection->getSchemaBuilder();

        /** @var User|null */
        $user = User::find($this->erasureRequest->user_id);

        // The user may have been deleted since the request was made.
        if (! $user?->exists) {
            return;
        }

        // Store these props here, as they'll be erased/anonymized in a moment
        $username = $user->getDisplayNameAttribute();
        $email = $user->email;

        $mode = $this->erasureRequest->processed_mode;

        if (! $mode) {
            throw new RuntimeException('Erasure request has no mode set.');
        }

        if ($this->settings->get('flarum-gdpr.allow-anonymization') === false && $mode === ErasureRequest::MODE_ANONYMIZATION) {
            throw new ValidationException(['mode' => 'Anonymization is not enabled.']);
        }
        if ($this->settings->get('flarum-gdpr.allow-deletion') === false && $mode === ErasureRequest::MODE_DELETION) {
            throw new ValidationException(['mode' => 'Deletion is not enabled.']);
        }

        $events->dispatch(new Erasing(
            $this->erasureRequest
        ));

        // Capture the user's locale on the shared translator before
        // anonymization wipes their preferences. The completion email below
        // re-uses the same translator instance, so this carries through.
        $translator->setLocale($user->getPreference('locale') ?? $this->settings->get('default_locale'));

        $this->{$mode}($user, $processor);

        $this->sendUserConfirmation($mode, $username, $email, $mailer, $translator, $view);

        $events->dispatch(new Erased(
            $username,
            $email,
            $mode,
            $user,
            $this->erasureRequest
        ));

        // A count from an earlier attempt no longer applies, and the same row
        // is reused when the user asks again.
        if ($this->erasureRequest->failure_count) {
            $this->erasureRequest->failure_count = 0;
            $this->erasureRequest->save();
        }
    }

    public function failed(?\Throwable $exception = null): void
    {
        $request = $this->erasureRequest->fresh();

        if (! $request?->isProcessing()) {
            return;
        }

        $user = User::query()->find($request->user_id);

        // A failure sending the completion email must not reopen a completed erasure.
        if (! $user || ($request->processed_mode === ErasureRequest::MODE_ANONYMIZATION && $user->anonymized)) {
            return;
        }

        $request->status = $request->status !== ErasureRequest::STATUS_MANUAL && $request->user_confirmed_at
            ? ErasureRequest::STATUS_USER_CONFIRMED
            : ErasureRequest::STATUS_MANUAL;
        $request->processed_at = null;
        $request->failure_count++;
        $request->save();

        resolve(LoggerInterface::class)->error(sprintf(
            'Erasure request %d for user %d failed (attempt %d). %s',
            $request->id,
            $request->user_id,
            $request->failure_count,
            $request->isConfirmed() ? 'The scheduler will retry it.' : 'A manual retry is required.'
        ), ['exception' => $exception]);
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
