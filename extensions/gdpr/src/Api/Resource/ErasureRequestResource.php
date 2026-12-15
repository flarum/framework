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
use Flarum\Gdpr\Events\ErasureCancelled;
use Flarum\Gdpr\Events\ErasureRequested;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Notifications\ConfirmErasureBlueprint;
use Flarum\Gdpr\Notifications\ErasureRequestCancelledBlueprint;
use Flarum\Notification\NotificationSyncer;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Builder;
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
            return ErasureRequest::query()->firstOrNew([
                'user_id' => $context->getActor()->id,
            ]);
        }

        return parent::newModel($context);
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->authenticated()
                ->before(function (Context $context) {
                    $actor = $context->getActor();

                    // If they signed up using a third party oauth provider, they won't have a password
                    // so we can't check it. We'll just assume they're authenticated.
                    if ($actor->loginProviders()->count() === 0 && ! $actor->checkPassword(Arr::get($context->body(), 'meta.password', ''))) {
                        throw new ValidationException(['password' => 'Incorrect password']);
                    }

                    $existing = ErasureRequest::query()->where('user_id', $actor->id)->first();
                    if ($existing && $existing->status === ErasureRequest::STATUS_PROCESSING) {
                        throw new ValidationException(['request' => 'This erasure request is already being processed.']);
                    }
                }),
            Endpoint\Update::make()
                ->can('process'),
            Endpoint\Endpoint::make('cancel')
                ->route('POST', '{id}/cancel')
                ->authenticated()
                ->can('cancel')
                ->action(function (Context $context) {
                    /** @var ErasureRequest $request */
                    $request = $context->model;

                    $request->cancelled_at = Carbon::now();
                    $request->status = ErasureRequest::STATUS_CANCELLED;
                    $request->user_confirmed_at = null;
                    $request->verification_token = null;
                    $request->save();

                    $this->notifications->sync(new ErasureRequestCancelledBlueprint($request), [$request->user]);

                    $this->events->dispatch(new ErasureCancelled($context->getActor(), $request));
                })
                ->response(fn () => new EmptyResponse(204)),
            Endpoint\Index::make()
                ->can('processErasure')
                ->defaultInclude(['user'])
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
            Schema\Str::make('processedMode')
                ->writableOnUpdate()
                ->requiredOnUpdate()
                ->in(array_keys(array_filter([
                    ErasureRequest::MODE_ANONYMIZATION => $this->settings->get('flarum-gdpr.allow-anonymization'),
                    ErasureRequest::MODE_DELETION => $this->settings->get('flarum-gdpr.allow-deletion'),
                ]))),
            Schema\Str::make('processorComment')
                ->writableOnUpdate()
                ->maxLength(65535)
                ->nullable(),

            Schema\Relationship\ToOne::make('user')
                ->includable()
                ->inverse('erasureRequest')
                ->type('users'),
            Schema\Relationship\ToOne::make('processedBy')
                ->includable()
                ->type('users'),
        ];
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
        $model->cancelled_at = null;
        $model->processed_at = null;
        $model->processed_by = null;
        $model->processed_mode = null;
        $model->processor_comment = null;
        $model->auto_attempts = 0;

        return $model;
    }

    public function created(object $model, OriginalContext $context): ?object
    {
        $this->notifications->sync(new ConfirmErasureBlueprint($model), [$context->getActor()]);

        $this->events->dispatch(new ErasureRequested($context->getActor(), $model));

        return $model;
    }

    public function updating(object $model, OriginalContext $context): ?object
    {
        $model->status = ErasureRequest::STATUS_PROCESSING;
        $model->processed_by = $context->getActor()->id;
        $model->processed_at = null;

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

        // With a synchronous queue the job has already run and updated the
        // request, so show its outcome instead of the pre-job state.
        $model->refresh();

        return $model;
    }
}
