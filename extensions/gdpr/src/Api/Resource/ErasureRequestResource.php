<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Api\Resource;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\ErasureModes;
use Flarum\Gdpr\Events\ErasureCancelled;
use Flarum\Gdpr\Events\ErasureRequested;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Notifications\ConfirmErasureBlueprint;
use Flarum\Gdpr\Notifications\ErasureRequestCancelledBlueprint;
use Flarum\Notification\Job\SendEmailNotificationJob;
use Flarum\Notification\NotificationSyncer;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\PasswordConfirmation;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laminas\Diactoros\Response\EmptyResponse;
use Throwable;
use Tobyz\JsonApiServer\Context as OriginalContext;

/**
 * @extends Resource\AbstractDatabaseResource<ErasureRequest>
 */
class ErasureRequestResource extends Resource\AbstractDatabaseResource
{
    public function __construct(
        protected NotificationSyncer $notifications,
        protected SettingsRepositoryInterface $settings,
        protected Queue $queue,
        protected Dispatcher $events,
        protected ConnectionInterface $db,
        protected PasswordConfirmation $passwordConfirmation,
    ) {
    }

    public function routeNamePrefix(): ?string
    {
        return 'gdpr';
    }

    public function type(): string
    {
        return 'user-erasure-requests';
    }

    public function model(): string
    {
        return ErasureRequest::class;
    }

    public function scope(Builder $query, OriginalContext $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function query(OriginalContext $context): object
    {
        if ($context->listing(self::class)) {
            // A request whose user has since been deleted has nothing left to erase or to show.
            return parent::query($context)
                ->where('status', ErasureRequest::STATUS_USER_CONFIRMED)
                ->whereHas('user');
        }

        return parent::query($context);
    }

    public function newModel(OriginalContext $context): object
    {
        if ($context->creating(self::class)) {
            return new ErasureRequest();
        }

        return parent::newModel($context);
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->authenticated()
                ->before(function (Context $context): void {
                    $actor = $context->getActor();

                    // If they signed up using a third party oauth provider, they won't have a password
                    // so we can't check it. We'll just assume they're authenticated.
                    if ($actor->loginProviders()->count() === 0 && ! $this->passwordConfirmation->check($actor, Arr::get($context->body(), 'meta.password'))) {
                        throw new ValidationException(['password' => 'Incorrect password']);
                    }

                    $existing = ErasureRequest::query()->where('user_id', $actor->id)->first();
                    if ($existing && $existing->isInProgress()) {
                        throw new ValidationException(['request' => 'This erasure request is already being processed.']);
                    }
                }),
            Endpoint\Update::make()
                ->can('process'),
            Endpoint\Endpoint::make('cancel')
                ->route('POST', '{id}/cancel')
                ->authenticated()
                ->can('cancel')
                ->action(function (Context $context): void {
                    /** @var ErasureRequest $request */
                    $request = $context->model;

                    $cancelled = ErasureRequest::query()
                        ->whereKey($request->id)
                        ->whereIn('status', [
                            ErasureRequest::STATUS_AWAITING_USER_CONFIRMATION,
                            ErasureRequest::STATUS_USER_CONFIRMED,
                        ])
                        ->whereNull('processed_at')
                        ->update([
                            'cancelled_at' => Carbon::now(),
                            'status' => ErasureRequest::STATUS_CANCELLED,
                            'user_confirmed_at' => null,
                            'verification_token' => null,
                            'confirmation_ip' => null,
                        ]);

                    if ($cancelled === 0) {
                        throw new PermissionDeniedException();
                    }

                    $request->refresh();

                    if ($request->user) {
                        $this->notifications->sync(new ErasureRequestCancelledBlueprint($request), [$request->user]);
                    }

                    $this->events->dispatch(new ErasureCancelled($context->getActor(), $request));
                })
                ->response(fn (): EmptyResponse => new EmptyResponse(204)),
            Endpoint\Index::make()
                ->can('processErasure')
                ->defaultInclude(['user', 'processedBy'])
                ->eagerLoad(['user.groups', 'processedBy.groups'])
                ->paginate(),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('status'),
            Schema\Str::make('reason')
                ->nullable()
                ->writableOnCreate(),
            Schema\DateTime::make('createdAt'),
            Schema\DateTime::make('userConfirmedAt'),
            Schema\DateTime::make('processedAt'),
            Schema\Integer::make('autoAttempts'),
            Schema\Str::make('processedMode')
                ->visible($this->canProcess(...))
                ->writableOnUpdate()
                ->requiredOnUpdate()
                ->in((new ErasureModes($this->settings))->enabled()),
            Schema\Boolean::make('modeChosen')
                ->visible($this->canProcess(...)),
            Schema\Str::make('processorComment')
                ->visible($this->canProcess(...))
                ->writableOnUpdate()
                ->maxLength(65535)
                ->nullable(),

            Schema\Relationship\ToOne::make('user')
                ->includable()
                ->inverse('erasureRequest')
                ->type('users'),
            Schema\Relationship\ToOne::make('processedBy')
                ->visible($this->canProcess(...))
                ->includable()
                // Not a relation of User: the inverse guessed by default is, and
                // makes this request the moderator's own.
                ->inverse('processedErasureRequests')
                ->type('users'),
        ];
    }

    protected function canProcess(ErasureRequest $request, Context $context): bool
    {
        return $context->getActor()->hasPermission('processErasure');
    }

    public function sorts(): array
    {
        return [
            // SortColumn::make('createdAt'),
        ];
    }

    public function creating(object $model, OriginalContext $context): ?object
    {
        $model->user_id = $context->getActor()->id;
        $model->status = ErasureRequest::STATUS_AWAITING_USER_CONFIRMATION;
        $model->verification_token = Str::random(40);
        $model->created_at = Carbon::now();
        $model->user_confirmed_at = null;
        $model->confirmation_ip = null;
        $model->cancelled_at = null;
        $model->processed_at = null;
        $model->processed_by = null;
        $model->processed_mode = null;
        $model->mode_chosen = false;
        $model->processor_comment = null;
        $model->processing_started_at = null;
        $model->previous_state = null;
        $model->auto_attempts = 0;

        return $model;
    }

    public function create(object $model, OriginalContext $context): object
    {
        try {
            return $this->db->transaction(function () use ($model) {
                /** @var ErasureRequest|null $existing */
                $existing = ErasureRequest::query()
                    ->where('user_id', $model->user_id)
                    ->lockForUpdate()
                    ->first();

                if ($existing && $existing->isInProgress()) {
                    throw new ValidationException(['request' => 'This erasure request is already being processed.']);
                }

                if ($existing) {
                    $existing->forceFill($model->getAttributes());
                    $existing->save();

                    return $existing;
                }

                $model->save();

                return $model;
            });
        } catch (UniqueConstraintViolationException $e) {
            /** @var ErasureRequest|null $existing */
            $existing = ErasureRequest::query()->where('user_id', $model->user_id)->first();
            if ($existing && $existing->isInProgress()) {
                throw new ValidationException(['request' => 'This erasure request is already being processed.']);
            }

            throw $e;
        }
    }

    public function created(object $model, OriginalContext $context): ?object
    {
        $actor = $context->getActor();

        // Not through the notification driver, which carries on when an email can't
        // be sent: only the link in this one can confirm the request.
        if ($actor->shouldEmail(ConfirmErasureBlueprint::getType())) {
            $this->queue->push(new SendEmailNotificationJob(new ConfirmErasureBlueprint($model), $actor));
        }

        $this->events->dispatch(new ErasureRequested($actor, $model));

        return $model;
    }

    public function update(object $model, OriginalContext $context): object
    {
        // Not Arr::get(): a key with dots in it would win over the attributes
        // that were validated.
        $data = $context->body()['data']['attributes'] ?? [];

        $attributes = array_merge($model->getDirty(), [
            'status' => ErasureRequest::STATUS_PROCESSING,
            'processed_by' => $context->getActor()->id,
            'processed_at' => null,
            // From the request only: the model may still have a previous moderator's.
            'processed_mode' => $data['processedMode'] ?? null,
            'processor_comment' => $data['processorComment'] ?? null,
            'mode_chosen' => true,
            'processing_started_at' => Carbon::now(),
            'requeue_attempts' => 0,
        ]);

        $claimed = ErasureRequest::query()
            ->whereKey($model->id)
            ->where('status', ErasureRequest::STATUS_USER_CONFIRMED)
            ->whereNotNull('user_confirmed_at')
            ->whereNull('processed_at')
            ->whereNull('cancelled_at')
            ->update($attributes);

        if ($claimed === 0) {
            throw new PermissionDeniedException();
        }

        $model->refresh();

        return $model;
    }

    public function updated(object $model, OriginalContext $context): ?object
    {
        try {
            $this->queue->push(new ErasureJob($model));
        } catch (Throwable $e) {
            $model->releaseProcessing();

            throw $e;
        }

        // Refresh so synchronous queues return the completed request state.
        $model->refresh();

        return $model;
    }
}
