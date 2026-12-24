<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Push\Jobs;

use Flarum\Database\AbstractModel;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogAudience;
use Flarum\Messages\DialogMessage;
use Flarum\User\User;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SendDialogMessageJob extends Job
{
    /**
     * This broadcast, among others of the same event for the same message.
     * Events such as a like happen to one message again and again, each with
     * news of its own: the lock only keeps this broadcast from running twice
     * at once, rather than dropping the next while this one is being sent.
     * Null in a job queued before there was one, which unserialising leaves
     * as it is: the constructor doesn't run.
     */
    private ?string $dispatch = null;

    public function __construct(
        private string $event,
        private AbstractModel $model
    ) {
        parent::__construct();

        $this->dispatch = (string) Str::uuid();
    }

    public function __invoke(Queue $queue): void
    {
        /** @var DialogMessage $message */
        $message = $this->model;

        $this->getConnectedDialogUsers($message->dialog)
            ->each(function (User $recipient) use ($queue): void {
                $queue->push(
                    new SendGeneratedPayloadJob($this->event, $this->model, $recipient, dispatch: $this->dispatch)
                );
            });
    }

    /**
     * @return Collection&iterable<User>
     * @throws \Pusher\PusherException
     */
    private function getConnectedDialogUsers(Dialog $dialog): Collection
    {
        $response = $this->pusher()->getChannels([
            'filter_by_prefix' => 'private-user='
        ]);

        $users = Collection::make();

        /** @phpstan-ignore-next-line */
        if (! $response) {
            return $users;
        }

        foreach ($response->channels as $name => $channel) {
            $users->put($name, Str::after($name, 'private-user='));
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, User> $users */
        $users = DialogAudience::users($dialog)->find($users->unique()->values());

        return $users->values();
    }

    public function middleware(): array
    {
        $key = sprintf(
            '%s:%s.%s',
            $this->event,
            $this->model->getTable(),
            $this->model->getKey()
        ).($this->dispatch ? ':'.$this->dispatch : '');

        return [
            (new WithoutOverlapping($key))->dontRelease(),
            ...parent::middleware(),
        ];
    }
}
