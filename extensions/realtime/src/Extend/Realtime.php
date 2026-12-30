<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Extend;

use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\Foundation\ContainerUtil;
use Flarum\Realtime\Push\RealtimeRegistry;
use Flarum\Realtime\Websocket\Api\ChannelRegistry;
use Flarum\Realtime\Websocket\Api\PresenceChannelAuthorizer;
use Flarum\Realtime\Websocket\Settings;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

class Realtime implements ExtenderInterface
{
    protected array $configuration = [];

    /**
     * @var array<int, array{events: string[], getModel: callable, getActor: callable|null, eventName: string|null}>
     */
    protected array $modelEvents = [];

    /**
     * @var array<int, array{events: string[], getMessage: callable}>
     */
    protected array $dialogEvents = [];

    protected array $dialogRemovals = [];

    /**
     * @var array<int, array{events: string[], getPayloads: callable}>
     */
    protected array $userBroadcasts = [];

    /**
     * @var array<int, array{events: string[], getDiscussion: callable, eventName: string}>
     */
    protected array $flagEvents = [];

    /**
     * @var array<class-string<AbstractModel>, string>
     */
    protected array $modelEndpoints = [];

    /**
     * @var array<string, callable[]>
     */
    protected array $presenceChannelGuards = [];

    /**
     * @var array<int, array{subject: string, authorize: callable|string|array, scoped: bool, clientEvents: bool}>
     */
    protected array $privateChannels = [];

    /**
     * @var array<int, array{subject: string, authorize: callable|string|array, scoped: bool, clientEvents: bool}>
     */
    protected array $presenceChannels = [];

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->afterResolving(Settings::class, function (Settings $settings): void {
            // It replaces what any other extender has configured.
            if ($this->configuration !== []) {
                $settings->use($this->configuration);
            }
        });

        $container->afterResolving(ChannelRegistry::class, function (ChannelRegistry $registry) use ($container): void {
            foreach ($this->privateChannels as $channel) {
                $registry->addPrivate($channel['subject'], $this->wrapChannelCallback($channel['authorize'], $container), $channel['scoped'], $channel['clientEvents']);
            }

            foreach ($this->presenceChannels as $channel) {
                $registry->addPresence($channel['subject'], $this->wrapChannelCallback($channel['authorize'], $container), $channel['scoped'], $channel['clientEvents']);
            }
        });

        $container->afterResolving(PresenceChannelAuthorizer::class, function (PresenceChannelAuthorizer $authorizer): void {
            foreach ($this->presenceChannelGuards as $channel => $callbacks) {
                foreach ($callbacks as $callback) {
                    $authorizer->add($channel, $callback);
                }
            }
        });

        $container->afterResolving(RealtimeRegistry::class, function (RealtimeRegistry $registry): void {
            foreach ($this->modelEvents as $entry) {
                $registry->addModelEvent($entry['events'], $entry['getModel'], $entry['getActor'], $entry['eventName']);
            }

            foreach ($this->dialogEvents as $entry) {
                $registry->addDialogEvent($entry['events'], $entry['getMessage']);
            }

            foreach ($this->dialogRemovals as $entry) {
                $registry->addDialogRemoval($entry['events'], $entry['getRemoval']);
            }

            foreach ($this->userBroadcasts as $entry) {
                $registry->addUserBroadcast($entry['events'], $entry['getPayloads']);
            }

            foreach ($this->flagEvents as $entry) {
                $registry->addFlagEvent($entry['events'], $entry['getDiscussion'], $entry['eventName']);
            }

            foreach ($this->modelEndpoints as $modelClass => $endpoint) {
                $registry->addModelEndpoint($modelClass, $endpoint);
            }
        });
    }

    // -------------------------------------------------------------------------
    // Server configuration
    // -------------------------------------------------------------------------

    /**
     * Provide the full url to the running `php flarum realtime:serve` daemon.
     * In case you proxy it, use the outside URL.
     *
     * @example https://wss.flarum.site
     * @example https://flarum.site:9001
     *
     * @see `php flarum realtime:serve --help`
     */
    public function daemonUrl(string $url): self
    {
        $parsed = parse_url($url);

        if (! empty($parsed['path'])) {
            throw new InvalidArgumentException('Paths are not possible in websocket connections.');
        }

        $this->configuration['php-client-secure'] = ($parsed['scheme'] ?? 'http') === 'https';
        $this->configuration['php-client-host'] = $parsed['host'] ?? '';
        $this->configuration['php-client-port'] = $parsed['port'] ?? null;

        $this->configuration['js-client-secure'] = ($parsed['scheme'] ?? 'http') === 'https';
        $this->configuration['js-client-host'] = $parsed['host'] ?? '';
        $this->configuration['js-client-port'] = $parsed['port'] ?? null;

        return $this;
    }

    /**
     * Set maximum number of allowed websocket connections.
     */
    public function maxConnections(int $connections): self
    {
        $this->configuration['max-connections'] = $connections;

        return $this;
    }

    /**
     * Set the Pusher app key and secret used for channel authentication.
     * The key is sent to clients; the secret is used server-side only.
     */
    public function app(string $key, string $secret): self
    {
        $this->configuration['app-key'] = $key;
        $this->configuration['app-secret'] = $secret;

        return $this;
    }

    /**
     * Override arbitrary settings values.
     */
    public function use(array $settings): self
    {
        $this->configuration = array_merge($this->configuration, $settings);

        return $this;
    }

    // -------------------------------------------------------------------------
    // Event broadcast registration
    // -------------------------------------------------------------------------

    /**
     * Broadcast a model-based event to connected users.
     *
     * The `$getModel` callback receives the event object and must return the
     * Eloquent model to broadcast (Post, Discussion, User, etc.). Realtime uses
     * the model to resolve which users should receive the payload and to make
     * the internal API request that generates the personalised JSON:API payload.
     *
     * The optional `$getActor` callback returns the User who caused the event.
     * Their other sessions receive the broadcast like anyone else's; only the
     * browser tab whose request caused it is left out, when it sent its
     * websocket's socket ID (the forum's own requests do).
     *
     * The optional `$eventName` overrides the Pusher channel event name. When
     * omitted the fully-qualified PHP class name of the event is used.
     *
     * Example (in an extension's extend.php):
     *
     *   (new Extend\Conditional())
     *       ->whenExtensionEnabled('flarum-realtime', fn () => [
     *           (new \Flarum\Realtime\Extend\Realtime())
     *               ->broadcastModelEvent(
     *                   [\Flarum\Likes\Event\PostWasLiked::class, \Flarum\Likes\Event\PostWasUnliked::class],
     *                   fn ($event) => $event->post,
     *                   fn ($event) => $event->user,
     *                   'likesMutation'
     *               ),
     *       ]),
     *
     * @param string|string[] $events  One or more fully-qualified event class names.
     * @param callable(object): AbstractModel $getModel
     * @param callable(object): ?User|null $getActor
     * @param string|null $eventName  Pusher event name sent to JS clients.
     */
    public function broadcastModelEvent(
        string|array $events,
        callable $getModel,
        ?callable $getActor = null,
        ?string $eventName = null
    ): self {
        $this->modelEvents[] = [
            'events' => (array) $events,
            'getModel' => $getModel,
            'getActor' => $getActor,
            'eventName' => $eventName,
        ];

        return $this;
    }

    /**
     * Broadcast a private dialog message event to connected dialog participants.
     *
     * The `$getMessage` callback receives the event object and must return the
     * DialogMessage model. Realtime sends the payload only to users who are
     * members of the dialog and are currently connected.
     *
     * Example:
     *
     *   (new \Flarum\Realtime\Extend\Realtime())
     *       ->broadcastDialogEvent(
     *           \Flarum\Messages\DialogMessage\Event\Created::class,
     *           fn ($event) => $event->message,
     *       )
     *       ->registerModelEndpoint(\Flarum\Messages\DialogMessage::class, 'dialog-messages')
     *       ->registerModelEndpoint(\Flarum\Messages\Dialog::class, 'dialogs'),
     *
     * @param string|string[] $events
     * @param callable(object): \Flarum\Messages\DialogMessage $getMessage
     */
    public function broadcastDialogEvent(string|array $events, callable $getMessage): self
    {
        $this->dialogEvents[] = [
            'events' => (array) $events,
            'getMessage' => $getMessage,
        ];

        return $this;
    }

    /**
     * Tell connected dialog participants that a message was deleted for good.
     *
     * Once a message is deleted there is nothing left to render, and deleting a
     * dialog's last message deletes the dialog and its memberships with it. So
     * the `$getRemoval` callback returns what the event recorded beforehand:
     * the message and dialog IDs, whether the dialog was deleted too, and the
     * IDs of the users who could see the message. Those of them who are
     * connected receive `{data: {type: 'dialog-messages', id}, meta: {dialogId,
     * dialogDeleted}}` on their own channel, under the event's class name.
     *
     * Example:
     *
     *   (new \Flarum\Realtime\Extend\Realtime())
     *       ->broadcastDialogRemoval(
     *           \Flarum\Messages\DialogMessage\Event\Deleted::class,
     *           fn ($event) => [
     *               'id' => $event->message->id,
     *               'dialogId' => $event->dialogId,
     *               'dialogDeleted' => $event->dialogDeleted,
     *               'userIds' => $event->memberIds,
     *           ],
     *       ),
     *
     * @param string|string[] $events
     * @param callable(object): array{id: int, dialogId: int, dialogDeleted: bool, userIds: int[]} $getRemoval
     */
    public function broadcastDialogRemoval(string|array $events, callable $getRemoval): self
    {
        $this->dialogRemovals[] = [
            'events' => (array) $events,
            'getRemoval' => $getRemoval,
        ];

        return $this;
    }

    /**
     * Send a payload of your own to particular users, on their own channels,
     * under the event's class name.
     *
     * The callback returns each user's payload keyed by user ID; empty sends
     * nothing. It runs when the event is raised and again when the broadcast
     * is sent (later, with a queue worker), and what it returns then is sent.
     * The event is queued, so give it SerializesModels if it carries models.
     *
     * Realtime checks nothing about these users: the callback must leave out
     * anyone who may not see the payload.
     *
     * Example:
     *
     *   (new \Flarum\Realtime\Extend\Realtime())
     *       ->broadcastToUsers(
     *           \Acme\Event\TaskAssigned::class,
     *           fn ($event) => [$event->assignee->id => ['taskId' => (string) $event->task->id]],
     *       ),
     *
     * @param string|string[] $events
     * @param callable(object): array<int, array<string, mixed>> $getPayloads
     */
    public function broadcastToUsers(string|array $events, callable $getPayloads): self
    {
        $this->userBroadcasts[] = [
            'events' => (array) $events,
            'getPayloads' => $getPayloads,
        ];

        return $this;
    }

    /**
     * Broadcast a flag/moderation event only to users who have permission to
     * view flags on the relevant discussion.
     *
     * The `$getDiscussion` callback receives the event object and must return
     * the Discussion the flag belongs to. Only connected users with the
     * `discussion.viewFlags` permission receive the broadcast.
     *
     * Example:
     *
     *   (new \Flarum\Realtime\Extend\Realtime())
     *       ->broadcastFlagEvent(
     *           [\Flarum\Flags\Event\Created::class, \Flarum\Flags\Event\Deleting::class],
     *           fn ($event) => $event->flag->post->discussion,
     *           'flagged'
     *       ),
     *
     * @param string|string[] $events
     * @param callable(object): Discussion $getDiscussion
     * @param string $eventName  Pusher event name sent to JS clients.
     */
    public function broadcastFlagEvent(
        string|array $events,
        callable $getDiscussion,
        string $eventName
    ): self {
        $this->flagEvents[] = [
            'events' => (array) $events,
            'getDiscussion' => $getDiscussion,
            'eventName' => $eventName,
        ];

        return $this;
    }

    /**
     * Register an Eloquent model class → JSON:API endpoint mapping.
     *
     * The payload Generator uses this to make internal API requests when
     * building the personalised payload to broadcast. Core models (Discussion,
     * Post, User) are registered by default. Extensions that broadcast
     * additional model types (e.g. DialogMessage) must register them here.
     *
     * @param class-string<AbstractModel> $modelClass
     * @param string $endpoint  The API endpoint path segment, e.g. 'dialog-messages'.
     */
    public function registerModelEndpoint(string $modelClass, string $endpoint): self
    {
        $this->modelEndpoints[$modelClass] = $endpoint;

        return $this;
    }

    // -------------------------------------------------------------------------
    // Channels
    // -------------------------------------------------------------------------

    /**
     * Register a private channel, and how to decide who may subscribe to it.
     *
     * The channel is scoped to one object: its name is `private-{subject}={id}`, and
     * the callback gets the actor and the id. Pass `scoped: false` for a forum-wide
     * `private-{subject}`, where the id is null. Only `true` admits the actor.
     *
     *  - Guests reach the callback. A members-only channel has to refuse them itself.
     *  - The id comes from the client. PostgreSQL refuses to compare a number beyond
     *    the column's range, so check it with `IntegerKey::fits()` before a query.
     *  - The check isn't repeated while the socket stays open. A member whose session
     *    ends is dropped, but one who only loses the permission isn't.
     *  - Pass `clientEvents: true` to let subscribers send each other `client-` events.
     *    They are relayed as they are: don't trust who one says it is from.
     *
     * Example (in an extension's extend.php):
     *
     *   (new Extend\Conditional())
     *       ->whenExtensionEnabled('flarum-realtime', fn () => [
     *           (new \Flarum\Realtime\Extend\Realtime())
     *               ->privateChannel('acme-readers', function (User $actor, int $id): bool {
     *                   $discussion = IntegerKey::fits(new Discussion, $id)
     *                       ? Discussion::whereVisibleTo($actor)->find($id)
     *                       : null;
     *
     *                   return $discussion !== null
     *                       && $actor->can('acme-readers.view', $discussion);
     *               }),
     *       ]),
     *
     * @param string $subject  Letters, digits and hyphens, starting with a letter but not
     *                         with `encrypted-`. Prefix it with your extension's name: a
     *                         subject registered twice refuses everyone.
     * @param callable(User $actor, ?int $id): bool|class-string|array{class-string, string} $authorize
     * @param bool $scoped  Whether the channel name carries `={id}`.
     * @param bool $clientEvents  Whether subscribers may send `client-` events to each other.
     */
    public function privateChannel(string $subject, callable|string|array $authorize, bool $scoped = true, bool $clientEvents = false): self
    {
        $this->assertChannelSubject($subject);

        $this->privateChannels[] = ['subject' => $subject, 'authorize' => $authorize, 'scoped' => $scoped, 'clientEvents' => $clientEvents];

        return $this;
    }

    /**
     * Register a presence channel, and how to decide who may subscribe to it.
     *
     * As {@link privateChannel()}, but its subscribers see who else is there, and who
     * joins and leaves. The callback returns the data to show them about the actor, a
     * non-empty array, or false to refuse. They always get the actor's user id with
     * it, so refuse anyone who must not be identified.
     *
     * Guests are refused before the callback runs.
     *
     * Keep the data small. The client sends it back over the socket, which closes on
     * a message larger than `max-message-size` (16 KB by default).
     *
     * To add a condition to a channel someone else registered, use
     * {@link authorizePresenceChannel()}.
     *
     * Example:
     *
     *   (new \Flarum\Realtime\Extend\Realtime())
     *       ->presenceChannel('acme-room', function (User $actor): array|false {
     *           return $actor->hasPermission('acme-room.join')
     *               ? ['displayName' => $actor->display_name]
     *               : false;
     *       }, scoped: false),
     *
     * @param string $subject  See {@link privateChannel()}.
     * @param callable(User $actor, ?int $id): (array<string, mixed>|false|null)|class-string|array{class-string, string} $authorize
     * @param bool $scoped  Whether the channel name carries `={id}`.
     * @param bool $clientEvents  Whether subscribers may send `client-` events to each other.
     */
    public function presenceChannel(string $subject, callable|string|array $authorize, bool $scoped = true, bool $clientEvents = false): self
    {
        $this->assertChannelSubject($subject);

        $this->presenceChannels[] = ['subject' => $subject, 'authorize' => $authorize, 'scoped' => $scoped, 'clientEvents' => $clientEvents];

        return $this;
    }

    /**
     * The auth endpoint would refuse any other subject without a word.
     */
    protected function assertChannelSubject(string $subject): void
    {
        if (! preg_match('~^'.ChannelRegistry::SUBJECT_PATTERN.'\z~', $subject)) {
            throw new InvalidArgumentException(
                "The channel subject \"$subject\" must be letters, digits and hyphens, starting with a letter but not with \"encrypted-\"."
            );
        }
    }

    /**
     * Nothing is checked or loaded before the channel is asked for: a callback that
     * can't be used would otherwise fail every channel, not just its own.
     */
    protected function wrapChannelCallback(callable|string|array $callback, Container $container): callable
    {
        return function (User $actor, ?int $id) use ($callback, $container): mixed {
            if (is_array($callback) && ! is_callable($callback)) {
                [$class, $method] = $callback;

                return $container->make($class)->$method($actor, $id);
            }

            return ContainerUtil::wrapCallback($callback, $container)($actor, $id);
        };
    }

    /**
     * Register a callback to authorize access to a presence channel.
     *
     * The callback receives the actor, the channel subject name (the part
     * after `presence-`, e.g. `'online'` for `presence-online`) and the id of the
     * object the channel is scoped to, or null if it is forum-wide. Return
     * `false` to deny; any other return value (including `null`) is treated as
     * a pass. All registered callbacks for the channel must pass before the
     * authentication response is issued.
     *
     * The actor is guaranteed to be a logged-in user — guests are rejected
     * before callbacks are invoked.
     *
     * Example (in an extension's extend.php):
     *
     *   (new Extend\Conditional())
     *       ->whenExtensionEnabled('flarum-realtime', fn () => [
     *           (new \Flarum\Realtime\Extend\Realtime())
     *               ->authorizePresenceChannel('online',
     *                   fn (User $actor) => $actor->hasPermission('viewOnlineUsersWidget')),
     *       ]),
     *
     * @param string $channel  Channel subject name, e.g. 'online'.
     * @param callable(User $actor, string $channel, ?int $id): bool $callback
     */
    public function authorizePresenceChannel(string $channel, callable $callback): self
    {
        $this->presenceChannelGuards[$channel][] = $callback;

        return $this;
    }
}
