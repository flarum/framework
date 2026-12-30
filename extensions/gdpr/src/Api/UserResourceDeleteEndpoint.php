<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Api;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractResource;
use Flarum\Database\UsesReadCommitted;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\ErasureModes;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\User\User;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Throwable;

class UserResourceDeleteEndpoint
{
    use UsesReadCommitted;

    public function __construct(
        protected ErasureModes $modes,
        protected Queue $queue,
        protected ConnectionInterface $db,
    ) {
    }

    public function __invoke(Endpoint\Delete $endpoint): Endpoint\Delete
    {
        return $endpoint->action(function (Context $context) use ($endpoint): null {
            $model = $context->model;

            /** @var AbstractResource $resource */
            $resource = $context->resource($context->collection->resource($model, $context));

            $context = $context->withResource($resource);

            $endpoint->callBeforeHook($context);

            $this->deleteAction($model, $context);

            $endpoint->callAfterHook($context, $model);

            return null;
        });
    }

    /**
     * @throws ValidationException
     */
    protected function deleteAction(User $user, Context $context): void
    {
        $actor = $context->getActor();
        $mode = Arr::get($context->body(), 'gdprMode', $this->modes->default());

        if ($mode === null) {
            throw new ValidationException(['mode' => 'The default erasure mode is not enabled.']);
        }

        if (! in_array($mode, $this->modes->enabled(), true)) {
            throw new ValidationException(['mode' => "Invalid or disabled erasure mode: $mode"]);
        }

        try {
            // InnoDB otherwise locks the gap when there is no erasure request for this user.
            $this->useReadCommitted($this->db);

            $erasureRequest = $this->db->transaction(function () use ($user, $actor, $mode): ErasureRequest {
                /** @var ErasureRequest|null $existing */
                $existing = ErasureRequest::query()
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing?->isStale()) {
                    $existing->releaseProcessing();
                }

                if ($existing && $existing->isInProgress()) {
                    throw new ValidationException(['request' => 'An erasure request for this user is already being processed.']);
                }

                // Do not treat an already-cancelled row (such as an earlier failed
                // admin deletion) as a prior request to restore; leaving previous_state
                // null lets a subsequent failed admin deletion keep its own created_at
                // and still be retried.
                $previousState = ($existing !== null
                    && ! ($existing->status === ErasureRequest::STATUS_CANCELLED && $existing->processed_at === null))
                    ? $existing->snapshotForRestore()
                    : null;
                $request = $existing ?? new ErasureRequest();
                $now = Carbon::now();

                ErasureRequest::unguard();

                try {
                    $request->user_id = $user->id;
                    $request->status = ErasureRequest::STATUS_MANUAL;
                    $request->created_at = $now;
                    $request->processed_mode = $mode;
                    $request->mode_chosen = false;
                    $request->processed_at = null;
                    $request->processed_by = $actor->id;
                    $request->cancelled_at = null;
                    $request->processor_comment = null;
                    $request->auto_attempts = 0;
                    $request->requeue_attempts = 0;
                    $request->processing_started_at = $now;
                    $request->previous_state = $previousState;
                    $request->save();
                } finally {
                    ErasureRequest::reguard();
                }

                return $request;
            });
        } catch (UniqueConstraintViolationException $e) {
            /** @var ErasureRequest|null $existing */
            $existing = ErasureRequest::query()->where('user_id', $user->id)->first();
            if ($existing && $existing->isInProgress()) {
                throw new ValidationException(['request' => 'An erasure request for this user is already being processed.']);
            }

            throw $e;
        }

        try {
            $this->queue->push(new ErasureJob($erasureRequest));
        } catch (Throwable $e) {
            $erasureRequest->releaseProcessing();

            throw $e;
        }
    }
}
