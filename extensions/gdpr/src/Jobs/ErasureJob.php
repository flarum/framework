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
use Flarum\Locale\LocaleManager;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;
use Illuminate\Mail\Message;
use Illuminate\Queue\TimeoutExceededException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class ErasureJob extends GdprJob
{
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

    public function __construct(private ErasureRequest $erasureRequest)
    {
        parent::__construct();

        $this->claimedBeforeDispatch = true;
        $this->dispatchedStatus = $erasureRequest->status;
        $this->dispatchedMode = $erasureRequest->processed_mode;
        $this->dispatchedProcessedBy = $erasureRequest->processed_by;
        $this->dispatchedProcessorComment = $erasureRequest->processor_comment;
        $this->dispatchedCreatedAt = $erasureRequest->created_at?->format('Y-m-d H:i:s');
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
        $this->translator = $translator;
        $this->filesystemFactory = $filesystemFactory;
        $this->settings = $settings;
        $this->url = $url;

        $this->schema = $connection->getSchemaBuilder();

        $erased = false;
        $username = '';
        $email = '';
        $mode = '';
        $locale = null;
        $user = null;

        try {
            // On MySQL and MariaDB, REPEATABLE READ hides replies committed
            // after the transaction starts and causes gap-lock contention and
            // MariaDB 11.8 snapshot errors on unrelated notification writes.
            // SET TRANSACTION applies only to the single transaction that follows.
            if ($connection instanceof Connection
                && $connection->transactionLevel() === 0
                && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
            ) {
                $connection->unprepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            $connection->transaction(function () use (
                $processor,
                $events,
                $translator,
                $logger,
                $locales,
                &$erased,
                &$username,
                &$email,
                &$mode,
                &$locale,
                &$user
            ) {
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

                if ($this->settings->get('flarum-gdpr.allow-anonymization') === false && $mode === ErasureRequest::MODE_ANONYMIZATION) {
                    throw new ValidationException(['mode' => 'Anonymization is not enabled.']);
                }
                if ($this->settings->get('flarum-gdpr.allow-deletion') === false && $mode === ErasureRequest::MODE_DELETION) {
                    throw new ValidationException(['mode' => 'Deletion is not enabled.']);
                }

                $events->dispatch(new Erasing($request));

                // Capture the user's locale before anonymization wipes their preferences.
                $locale = $user->getPreference('locale');
                if (! is_string($locale) || ! $locales->hasLocale($locale)) {
                    $locale = $this->settings->get('default_locale');
                }
                $translator->setLocale($locale);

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

        // Dispatch Erased before mail so audit listeners record the erasure even
        // if mail fails. Log listener errors rather than rethrowing so the worker
        // does not call failed() on a committed erasure and still sends mail.
        try {
            $events->dispatch(new Erased(
                $username,
                $email,
                $mode,
                $user,
                $this->erasureRequest
            ));
        } catch (Throwable $e) {
            $logger->error(
                sprintf('Could not dispatch Erased event for request #%d: %s', $this->erasureRequest->id, $e->getMessage()),
                ['exception' => $e, 'erasure_request_id' => $this->erasureRequest->id]
            );
        }

        try {
            if ($locale !== null) {
                $translator->setLocale($locale);
            }

            $this->sendUserConfirmation($mode, $username, $email, $mailer, $translator, $view);
        } catch (Throwable $e) {
            $logger->error(
                sprintf('Could not send erasure confirmation email for request #%d: %s', $this->erasureRequest->id, $e->getMessage()),
                ['exception' => $e, 'erasure_request_id' => $this->erasureRequest->id]
            );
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
        if ($this->claimedBeforeDispatch
            && $this->dispatchedStatus === ErasureRequest::STATUS_MANUAL
            && $this->dispatchedCreatedAt !== null
        ) {
            $current = ErasureRequest::query()->find($this->erasureRequest->id);

            if (! $current
                || $current->status !== ErasureRequest::STATUS_MANUAL
                || $current->processed_at !== null
                || $current->created_at?->format('Y-m-d H:i:s') !== $this->dispatchedCreatedAt
            ) {
                return;
            }
        }

        if ($this->erasureRequest->releaseProcessing()) {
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
                    'processed_by' => null,
                    'processed_mode' => null,
                    'processor_comment' => null,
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
            function (Message $message) use ($username, $email, $blueprint, $translator) {
                $message->to($email, $username)
                    ->subject($blueprint->getEmailSubject($translator));
            }
        );
    }
}
