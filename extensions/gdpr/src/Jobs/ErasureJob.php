<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Jobs;

use Carbon\Carbon;
use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\ErasureModes;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Notifications\ErasureCompletedBlueprint;
use Flarum\Http\AccessToken;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\LocaleManager;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Event\Deleting;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Builder;
use Illuminate\Mail\Message;
use Illuminate\Queue\TimeoutExceededException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class ErasureJob extends GdprJob
{
    use DispatchEventsTrait;

    protected Dispatcher $events;
    protected Builder $schema;
    protected TranslatorInterface $translator;
    protected Factory $filesystemFactory;
    protected SettingsRepositoryInterface $settings;
    protected UrlGenerator $url;

    /**
     * False when unserializing jobs queued before the transactional change,
     * which wrote processed_at before dispatch.
     */
    private bool $claimedBeforeDispatch = false;

    private ?string $dispatchedStatus = null;
    private ?string $dispatchedMode = null;
    private ?int $dispatchedProcessedBy = null;
    private ?string $dispatchedProcessorComment = null;
    private ?string $dispatchedCreatedAt = null;
    private ?string $dispatchedStartedAt = null;

    public function __construct(private ErasureRequest $erasureRequest)
    {
        parent::__construct();

        $this->claimedBeforeDispatch = true;
        $this->dispatchedStatus = $erasureRequest->status;
        $this->dispatchedMode = $erasureRequest->processed_mode;
        $this->dispatchedProcessedBy = $erasureRequest->processed_by;
        $this->dispatchedProcessorComment = $erasureRequest->processor_comment;
        $this->dispatchedCreatedAt = $erasureRequest->created_at?->format('Y-m-d H:i:s');
        $this->dispatchedStartedAt = $erasureRequest->processing_started_at?->format('Y-m-d H:i:s');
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
        LoggerInterface $logger,
        LocaleManager $locales,
    ): void {
        $this->events = $events;
        $this->translator = $translator;
        $this->filesystemFactory = $filesystemFactory;
        $this->settings = $settings;
        $this->url = $url;

        $this->schema = $connection->getSchemaBuilder();

        $previousLocale = $translator->getLocale();

        try {
            $this->logOutBeforeAnonymizing();

            // REPEATABLE READ causes gap-lock contention on unrelated notification
            // writes, and MariaDB 11.8 snapshot errors when a reply is committed
            // after the transaction starts.
            $this->useReadCommitted($connection);

            $connection->transaction(function () use (
                $processor,
                $events,
                $translator,
                $logger,
                $locales,
                $mailer,
                $view,
                $previousLocale
            ): void {
                /** @var ErasureRequest|null $request */
                $request = ErasureRequest::query()
                    ->lockForUpdate()
                    ->find($this->erasureRequest->id);

                if (! $request) {
                    $logger->warning(
                        sprintf('Skipping erasure job for request #%d: request no longer exists.', $this->erasureRequest->id),
                        ['erasure_request_id' => $this->erasureRequest->id]
                    );

                    return;
                }

                $isManualRetry = $this->claimedBeforeDispatch
                    && $this->dispatchedStatus === ErasureRequest::STATUS_MANUAL
                    && $this->dispatchedMode !== null;

                if ($isManualRetry) {
                    $sameManualRow = $this->dispatchedCreatedAt !== null
                        && $request->created_at?->format('Y-m-d H:i:s') === $this->dispatchedCreatedAt;

                    if ($request->status === ErasureRequest::STATUS_MANUAL
                        && ($this->dispatchedCreatedAt === null || $sameManualRow)
                    ) {
                        if ($request->processed_at !== null) {
                            $logger->warning(
                                sprintf('Skipping erasure job for request #%d: request was already processed.', $request->id),
                                ['erasure_request_id' => $request->id, 'status' => $request->status]
                            );

                            return;
                        }
                    } elseif ($request->status === ErasureRequest::STATUS_CANCELLED
                        && $sameManualRow
                        && $request->user_confirmed_at === null
                        && $request->verification_token === null
                    ) {
                        // A failed manual admin deletion without a prior member request
                        // is parked in STATUS_CANCELLED; reclaim it on explicit retry
                        // when nothing newer has replaced it.
                        $processedBy = $this->dispatchedProcessedBy;
                        if ($processedBy !== null && ! User::query()->whereKey($processedBy)->exists()) {
                            $processedBy = null;
                        }

                        $request->status = ErasureRequest::STATUS_MANUAL;
                        $request->cancelled_at = null;
                        $request->processed_mode = $this->dispatchedMode;
                        $request->processed_by = $processedBy;
                        $request->processor_comment = $this->dispatchedProcessorComment;
                        $request->processing_started_at = Carbon::now();
                        $request->requeue_attempts = 0;
                        $request->save();
                    } else {
                        $targetUser = User::query()->find($request->user_id);
                        if (! $targetUser || ($this->dispatchedMode === ErasureRequest::MODE_ANONYMIZATION && $targetUser->anonymized)) {
                            $logger->warning(
                                sprintf('Skipping retried manual erasure job for request #%d: user #%s is already erased.', $request->id, (string) $request->user_id),
                                ['erasure_request_id' => $request->id, 'user_id' => $request->user_id]
                            );

                            return;
                        }

                        throw new RuntimeException(sprintf(
                            'Cannot retry manual erasure request #%d: request state has changed to "%s".',
                            $request->id,
                            $request->status
                        ));
                    }
                } else {
                    if ($this->claimedBeforeDispatch && $request->processed_at !== null) {
                        $logger->warning(
                            sprintf('Skipping erasure job for request #%d: request was already processed.', $request->id),
                            ['erasure_request_id' => $request->id, 'status' => $request->status]
                        );

                        return;
                    }
                    // Pre-upgrade UserResourceDeleteEndpoint did not clear cancelled_at,
                    // so pre-upgrade jobs check only the status column.
                    $isCancelled = $this->claimedBeforeDispatch
                        ? $request->isCancelled()
                        : $request->status === ErasureRequest::STATUS_CANCELLED;

                    if ($isCancelled) {
                        $logger->warning(
                            sprintf('Skipping erasure job for request #%d: request was cancelled.', $request->id),
                            ['erasure_request_id' => $request->id, 'status' => $request->status]
                        );

                        return;
                    }

                    if ($this->claimedBeforeDispatch) {
                        if (! in_array($request->status, [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL], true)) {
                            $logger->warning(
                                sprintf('Skipping erasure job for request #%d: request is not queued for processing (status: %s). Re-process the request instead of retrying the failed job.', $request->id, $request->status),
                                ['erasure_request_id' => $request->id, 'status' => $request->status]
                            );

                            return;
                        }
                    } else {
                        if (! in_array($request->status, [ErasureRequest::STATUS_PROCESSED, ErasureRequest::STATUS_MANUAL, ErasureRequest::STATUS_PROCESSING], true)) {
                            $logger->warning(
                                sprintf('Skipping pre-upgrade erasure job for request #%d: unexpected status "%s".', $request->id, $request->status),
                                ['erasure_request_id' => $request->id, 'status' => $request->status]
                            );

                            return;
                        }
                    }
                }

                $this->erasureRequest = $request;

                /** @var User|null $user */
                $user = User::query()->lockForUpdate()->find($request->user_id);

                // The user may have been deleted since the request was made.
                if (! $user?->exists) {
                    if ($request->processed_at === null) {
                        $this->markProcessed($request);
                    }

                    $logger->warning(
                        sprintf('Skipping erasure job for request #%d: user #%s no longer exists.', $request->id, (string) $request->user_id),
                        ['erasure_request_id' => $request->id, 'user_id' => $request->user_id]
                    );

                    return;
                }

                if (! $this->claimedBeforeDispatch
                    && $request->processed_mode === ErasureRequest::MODE_ANONYMIZATION
                    && $user->anonymized
                ) {
                    $logger->warning(
                        sprintf('Skipping pre-upgrade erasure job for request #%d: user #%d is already anonymized.', $request->id, $user->id),
                        ['erasure_request_id' => $request->id, 'user_id' => $user->id]
                    );

                    return;
                }

                // Store these props here, as they'll be erased/anonymized in a moment.
                $username = $user->getDisplayNameAttribute();
                $email = $user->email;

                $mode = $request->processed_mode;

                if (! $mode) {
                    throw new RuntimeException('Erasure request has no mode set.');
                }

                if (! in_array($mode, (new ErasureModes($this->settings))->enabled(), true)) {
                    throw new ValidationException(['mode' => "The erasure mode \"$mode\" is not enabled."]);
                }

                $events->dispatch(new Erasing($request));

                // Capture the user's locale before anonymization wipes their preferences.
                $locale = $user->getPreference('locale');
                if (! is_string($locale) || ! $locales->hasLocale($locale)) {
                    $locale = $this->settings->get('default_locale');
                }

                // Registered before those of the data types and of Deleting's listeners, so that
                // a slow or failing one can't prevent the audit entry or the confirmation.
                $request->getConnection()->afterCommit(fn () => $this->announce(
                    new Erased($username, $email, $mode, $user, $request),
                    $locale,
                    $previousLocale,
                    $events,
                    $mailer,
                    $translator,
                    $view,
                    $logger
                ));

                if ($mode === ErasureRequest::MODE_DELETION) {
                    $events->dispatch(new Deleting($user, $request->processedBy ?? new Guest(), []));
                }

                $translator->setLocale($locale);

                $this->{$mode}($user, $processor);
                $this->markProcessed($request);
            });
        } catch (Throwable $e) {
            if ($this->job === null) {
                $this->releaseOnFailure();
            }

            throw $e;
        } finally {
            $translator->setLocale($previousLocale);
        }
    }

    private function announce(
        Erased $erased,
        ?string $locale,
        string $eventLocale,
        Dispatcher $events,
        Mailer $mailer,
        TranslatorInterface $translator,
        ViewFactory $view,
        LoggerInterface $logger
    ): void {
        // Dispatch Erased before mail so audit listeners record the erasure even
        // if mail fails. Log listener errors rather than rethrowing so the worker
        // does not call failed() on a committed erasure and still sends mail.
        try {
            $events->dispatch($erased);
        } catch (Throwable $e) {
            $logger->error(
                sprintf('Could not dispatch Erased event for request #%d: %s', $this->erasureRequest->id, $e->getMessage()),
                ['exception' => $e, 'erasure_request_id' => $this->erasureRequest->id]
            );
        }

        // Not after anonymizing: what is pending then, such as Renamed and
        // EmailChanged, carries the username and email that were just erased.
        if ($erased->mode === ErasureRequest::MODE_DELETION) {
            $this->announceDeletion($erased->user, $eventLocale, $translator, $logger);
        }

        $previousLocale = $translator->getLocale();

        try {
            if ($locale !== null) {
                $translator->setLocale($locale);
            }

            $this->sendUserConfirmation($erased->mode, $erased->username, $erased->email, $mailer, $translator, $view);
        } catch (Throwable $e) {
            $logger->error(
                sprintf('Could not send erasure confirmation email for request #%d: %s', $this->erasureRequest->id, $e->getMessage()),
                ['exception' => $e, 'erasure_request_id' => $this->erasureRequest->id]
            );
        } finally {
            $translator->setLocale($previousLocale);
        }
    }

    private function announceDeletion(User $user, string $locale, TranslatorInterface $translator, LoggerInterface $logger): void
    {
        $previousLocale = $translator->getLocale();

        try {
            $translator->setLocale($locale);

            $this->dispatchEventsFor($user, $this->erasureRequest->processedBy);
        } catch (Throwable $e) {
            $logger->error(
                sprintf('Could not dispatch the deletion events for request #%d: %s', $this->erasureRequest->id, $e->getMessage()),
                ['exception' => $e, 'erasure_request_id' => $this->erasureRequest->id]
            );
        } finally {
            $translator->setLocale($previousLocale);
        }
    }

    /**
     * The member's own requests would otherwise wait for the erasure, then write
     * their IP address or name to the anonymous account. Not rolled back if the
     * erasure fails, so only sessions, which they can renew by logging in.
     */
    private function logOutBeforeAnonymizing(): void
    {
        $userId = ErasureRequest::query()
            ->whereKey($this->erasureRequest->id)
            ->whereIn('status', [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL])
            ->whereNull('processed_at')
            ->where('processed_mode', ErasureRequest::MODE_ANONYMIZATION)
            ->value('user_id');

        if ($userId !== null) {
            AccessToken::query()
                ->where('user_id', $userId)
                ->whereIn('type', [SessionAccessToken::$type, RememberAccessToken::$type])
                ->delete();
        }
    }

    public function failed(Throwable $e): void
    {
        // Laravel calls failed() on a freshly unserialized copy of the job.
        // On a worker timeout the job's transaction is still open on the shared
        // connection, so roll it back before releasing the request.
        if ($e instanceof TimeoutExceededException) {
            $connection = $this->erasureRequest->getConnection();

            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }
        }

        $this->releaseOnFailure();
    }

    private function releaseOnFailure(): void
    {
        $startedBefore = $this->dispatchedStartedAt !== null ? Carbon::parse($this->dispatchedStartedAt) : null;

        if ($this->erasureRequest->releaseProcessing(startedBefore: $startedBefore)) {
            return;
        }

        if (! $this->claimedBeforeDispatch) {
            $user = User::query()->find($this->erasureRequest->user_id);
            if (! $user || $user->anonymized) {
                return;
            }

            $reset = ErasureRequest::query()
                ->whereKey($this->erasureRequest->id)
                ->where('status', ErasureRequest::STATUS_PROCESSED)
                ->update([
                    'status' => ErasureRequest::STATUS_USER_CONFIRMED,
                    'processed_at' => null,
                    'mode_chosen' => new Expression('processed_by is not null'),
                    'processing_started_at' => null,
                    'requeue_attempts' => 0,
                ]);

            if ($reset === 0) {
                $manual = ErasureRequest::query()
                    ->whereKey($this->erasureRequest->id)
                    ->where('status', ErasureRequest::STATUS_MANUAL)
                    ->first();

                if ($manual) {
                    if ($manual->user_confirmed_at !== null) {
                        $manual->status = ErasureRequest::STATUS_USER_CONFIRMED;
                        $manual->processed_at = null;
                        $manual->processed_by = null;
                        $manual->processed_mode = null;
                        $manual->processor_comment = null;
                        $manual->processing_started_at = null;
                        $manual->requeue_attempts = 0;
                        $manual->save();
                    } else {
                        $manual->status = ErasureRequest::STATUS_CANCELLED;
                        $manual->cancelled_at = Carbon::now();
                        $manual->processed_at = null;
                        $manual->processed_by = null;
                        $manual->processed_mode = null;
                        $manual->processor_comment = null;
                        $manual->processing_started_at = null;
                        $manual->requeue_attempts = 0;
                        $manual->save();
                    }
                }
            }
        }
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
        $request->processing_started_at = null;
        $request->requeue_attempts = 0;
        $request->previous_state = null;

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
            function (Message $message) use ($username, $email, $blueprint, $translator): void {
                $message->to($email, $username)
                    ->subject($blueprint->getEmailSubject($translator));
            }
        );
    }
}
