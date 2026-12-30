<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Channel;

use Carbon\Carbon;
use Flarum\Foundation\Config;
use Flarum\Realtime\Websocket\Concerns\Promises;
use Flarum\Realtime\Websocket\Settings;
use Illuminate\Support\Str;
use Ratchet\ConnectionInterface;
use React\Promise\PromiseInterface;
use stdClass;

class Manager
{
    use Promises;

    private array $channels = [];
    private int $maxConnections;
    private int $maxChannelsPerConnection;
    private int $maxClientEventsPerSecond;
    private array $urls;
    private array $users = [];
    private array $userSockets = [];

    /**
     * socketId => [channelName => true], the channels each connection currently
     * holds. Kept so a channel can be removed the moment its last connection
     * leaves (the channel's own connection list isn't enough — we need to know
     * which connection owned which channel without scanning the whole registry),
     * and so one connection's subscriptions can be capped. See
     * {@link $maxChannelsPerConnection}.
     *
     * @var array<string, array<string, true>>
     */
    private array $socketChannels = [];

    /**
     * socketId => user id, for connections that have successfully subscribed to
     * their own `private-user={id}` channel.
     *
     * That subscription is an authenticated identity claim: AuthController only
     * signs it when the actor's own id matches, and the signature is verified
     * against the socket ID before the subscription is accepted. So the channel
     * name tells us, authoritatively, who is on the other end of a socket.
     *
     * @var array<string, int>
     */
    private array $socketUsers = [];

    /**
     * socketId => hrtime when the socket opened, for every open socket, whether
     * or not it has subscribed to anything.
     *
     * @var array<string, int>
     */
    private array $openedAt = [];

    /**
     * userId => hrtime of their last termination. A signature never expires, so
     * one obtained before a revocation, for a socket not yet subscribed, would
     * still verify after it. Sockets opened before the cutoff may no longer join
     * that user's channel.
     *
     * @var array<int, int>
     */
    private array $terminatedAt = [];

    /**
     * socketId => how many more client events it may send now, and the hrtime
     * that was worked out. One second's worth is regained every second.
     *
     * @var array<string, array{left: float, at: int|float}>
     */
    private array $clientEvents = [];

    /**
     * socketId => channelName => the user and credential the forum signed into
     * that private or presence subscription. A credential is an access token
     * (`token:<id>`) or an API key (`apiKey:<id>`). Both are also deleted in
     * bulk, and tokens expire, without events, so they're checked periodically. See
     * {@link \Flarum\Realtime\Websocket\RevokedTokenSweep}.
     *
     * @var array<string, array<string, array{user: ?int, credential: ?string}>>
     */
    private array $socketBindings = [];

    /**
     * credential => hrtime it was found revoked, so a signature bound to it, held
     * for a socket that hadn't subscribed yet, is refused before it's served
     * anything. Kept for {@see REVOKED_HORIZON} at most: a signature used
     * after that is served until the quick check of new credentials drops it.
     *
     * @var array<string, int>
     */
    private array $revokedCredentials = [];

    private const MAX_CHANNEL_NAME_LENGTH = 200;

    private const REVOKED_HORIZON = 600 * 1_000_000_000;

    /**
     * credential => socketId => the sockets refused for it, and on which channels,
     * to be answered once the credential is checked again.
     *
     * @var array<string, array<string, array{connection: ConnectionInterface, channels: array<string, true>}>>
     */
    private array $declined = [];

    /** @var array<string, true> */
    private array $newCredentials = [];

    public function __construct(Settings $settings, Config $config)
    {
        $this->maxConnections = $settings->maxConnections;
        $this->maxChannelsPerConnection = $settings->maxChannelsPerConnection;
        $this->maxClientEventsPerSecond = $settings->maxClientEventsPerSecond;
        $this->urls = [
            parse_url($config->url(), PHP_URL_HOST),
            $settings->jsClientHost
        ];
    }

    public function allowsNewConnection(): bool
    {
        return count($this->openedAt) < $this->maxConnections;
    }

    public function getUrls(): array
    {
        return $this->urls;
    }

    public function getChannels(): PromiseInterface
    {
        return $this->createFulfilledPromise(
            $this->channels
        );
    }

    public function connectionPonged(ConnectionInterface $connection): PromiseInterface
    {
        /** @phpstan-ignore-next-line */
        $connection->lastPongedAt = Carbon::now();

        return $this->updateConnectionInChannels($connection);
    }

    public function find(string $channel): ?Channel
    {
        return $this->channels[$channel] ?? null;
    }

    public function has(string $channel): bool
    {
        return isset($this->channels[$channel]);
    }

    public function subscribeToChannel(ConnectionInterface $connection, string $channelName, stdClass $payload): PromiseInterface
    {
        /** @phpstan-ignore-next-line */
        $socketId = $connection->socketId;

        if (strlen($channelName) > self::MAX_CHANNEL_NAME_LENGTH) {
            return $this->createFulfilledPromise(false);
        }

        // A connection already holding its full quota of channels is refused
        // before anything is allocated. One unauthenticated socket must not be
        // able to grow the registry without bound by subscribing to endless
        // unique names — the connection limit counts sockets, not channels.
        // Re-subscribing to a channel this connection already holds is not a new
        // allocation, so it is never blocked.
        if (! isset($this->socketChannels[$socketId][$channelName])
            && count($this->socketChannels[$socketId] ?? []) >= $this->maxChannelsPerConnection) {
            return $this->createFulfilledPromise(false);
        }

        $isNewChannel = ! $this->has($channelName);
        $channel = $this->findOrCreate($channelName);

        // An invalid private/presence signature throws. A channel we created only
        // to serve this attempt must not outlive the rejection, or an
        // unauthenticated client could fill the registry with empty channels one
        // failed signature at a time.
        try {
            $binding = $this->binding($channel, $connection, $payload);

            // Checked before subscribe(), which tells a presence channel's
            // members, and the socket, who is there. After the signature, so an
            // unauthenticated client can't probe which users or credentials were revoked.
            $refusal = match (true) {
                $this->openedBeforeTermination($connection, $binding['user'] ?? null) => 'terminate',
                isset($binding['credential'], $this->revokedCredentials[$binding['credential']]) => 'decline',
                default => null,
            };

            $subscribed = $refusal === null && $channel->subscribe($connection, $payload);
        } catch (\Throwable $e) {
            if ($isNewChannel && ! $channel->hasConnections()) {
                unset($this->channels[$channelName]);
            }

            throw $e;
        }

        if ($refusal === 'terminate') {
            $this->terminate($connection);
        } elseif ($refusal === 'decline') {
            // Not closed: a reconnect would bring the same credential back, and if
            // the forum still accepts it, that would loop. Checked again in case
            // the daemon got it wrong (a clock ahead of the forum's, say).
            $this->declined[$binding['credential']][$socketId]['connection'] = $connection;
            $this->declined[$binding['credential']][$socketId]['channels'][$channelName] = true;
            $this->recheckCredentials([$binding['credential']]);
        }

        if ($subscribed) {
            $this->socketChannels[$socketId][$channelName] = true;
            $this->rememberUserChannel($connection, $channelName);
            $this->bind($connection, $channelName, $binding);
        } elseif ($isNewChannel && ! $channel->hasConnections()) {
            // A channel that declined the subscription and holds no one else.
            unset($this->channels[$channelName]);
        }

        return $this->createFulfilledPromise($subscribed);
    }

    public function unsubscribeFromChannel(ConnectionInterface $connection, string $channelName, stdClass $payload): PromiseInterface
    {
        if (! $this->has($channelName)) {
            return $this->createFulfilledPromise(false);
        }

        $channel = $this->find($channelName);

        /** @phpstan-ignore-next-line */
        if (isset($this->socketChannels[$connection->socketId][$channelName])) {
            /** @phpstan-ignore-next-line */
            unset($this->socketBindings[$connection->socketId][$channelName]);

            if ($this->isUserChannel($channelName)) {
                /** @phpstan-ignore-next-line */
                unset($this->socketUsers[$connection->socketId]);
            }
        }

        /** @phpstan-ignore-next-line */
        unset($this->socketChannels[$connection->socketId][$channelName]);

        $result = $channel->unsubscribe($connection);

        // Drop the channel once its last connection has gone, rather than
        // leaving an empty object in the long-lived registry.
        if (! $channel->hasConnections()) {
            unset($this->channels[$channelName]);
        }

        return $this->createFulfilledPromise($result);
    }

    /**
     * The authenticated user behind a connection, or null when the connection has
     * not subscribed to its own user channel (guests, or the brief window after a
     * reconnect before channels are re-established). Callers must treat null as
     * "unidentified" and fail closed. See {@link $socketUsers}.
     */
    public function userIdForConnection(ConnectionInterface $connection): ?int
    {
        /** @phpstan-ignore-next-line */
        return $this->socketUsers[$connection->socketId] ?? null;
    }

    private function isUserChannel(string $channelName): bool
    {
        return (bool) preg_match('/^private-user=[1-9]\d*$/', $channelName);
    }

    private function rememberUserChannel(ConnectionInterface $connection, string $channelName): void
    {
        if (preg_match('/^private-user=([1-9]\d*)$/', $channelName, $m)) {
            /** @phpstan-ignore-next-line */
            $this->socketUsers[$connection->socketId] = (int) $m[1];
        }
    }

    /**
     * Verifies the signature first: nothing in the payload is trusted before.
     *
     * @return array{user: ?int, credential: ?string}|null
     */
    private function binding(Channel $channel, ConnectionInterface $connection, stdClass $payload): ?array
    {
        $name = $channel->getName();

        if (! Str::startsWith($name, ['private-', 'presence-'])) {
            return null;
        }

        $channel->verifySignature($connection, $payload);

        $data = $payload->channel_data ?? null;
        $data = is_string($data) ? json_decode($data, true) : null;

        if (! is_array($data)) {
            $data = [];
        }

        if (preg_match('/^private-user=([1-9]\d*)$/', $name, $m)) {
            $user = (int) $m[1];
        } elseif (Str::startsWith($name, 'presence-')) {
            $user = isset($data['user_id']) && ctype_digit((string) $data['user_id']) ? (int) $data['user_id'] : null;
        } else {
            $user = is_int($data['user'] ?? null) ? $data['user'] : null;
        }

        $credential = match (true) {
            is_int($data['token'] ?? null) => "token:{$data['token']}",
            is_int($data['apiKey'] ?? null) => "apiKey:{$data['apiKey']}",
            default => null,
        };

        return $user === null && $credential === null ? null : ['user' => $user, 'credential' => $credential];
    }

    /**
     * @param array{user: ?int, credential: ?string}|null $binding
     */
    private function bind(ConnectionInterface $connection, string $channelName, ?array $binding): void
    {
        if ($binding === null) {
            return;
        }

        $credential = $binding['credential'];

        // A credential this socket already holds is being watched; checking it on
        // every channel joined would query again on each page a user opens.
        /** @phpstan-ignore-next-line */
        if ($credential !== null && ! in_array($credential, array_column($this->socketBindings[$connection->socketId] ?? [], 'credential'), true)) {
            $this->newCredentials[$credential] = true;
        }

        /** @phpstan-ignore-next-line */
        $this->socketBindings[$connection->socketId][$channelName] = $binding;
    }

    /**
     * @param string[] $credentials
     */
    public function recheckCredentials(array $credentials): void
    {
        foreach ($credentials as $credential) {
            $this->newCredentials[$credential] = true;
        }
    }

    /**
     * @param string[] $credentials
     */
    public function credentialsValid(array $credentials): void
    {
        foreach ($credentials as $id) {
            unset($this->revokedCredentials[$id]);

            // pusher-js never retries a subscription it got no answer to.
            foreach ($this->declined[$id] ?? [] as $socketId => $declined) {
                if (isset($this->openedAt[$socketId])) {
                    $this->terminate($declined['connection']);
                }
            }

            unset($this->declined[$id]);
        }
    }

    /**
     * Credentials bound since the last call: one revoked before any socket used
     * it isn't known yet, so a signature held for it would otherwise be served
     * until the next full sweep.
     *
     * @return string[]
     */
    public function takeNewCredentials(): array
    {
        $credentials = array_keys($this->newCredentials);
        $this->newCredentials = [];

        return $credentials;
    }

    /**
     * @return string[]
     */
    public function credentialsInUse(): array
    {
        $credentials = [];

        foreach ($this->socketBindings as $bindings) {
            foreach ($bindings as $binding) {
                if ($binding['credential'] !== null) {
                    $credentials[$binding['credential']] = true;
                }
            }
        }

        return array_keys($credentials);
    }

    /**
     * @param string[] $credentials
     */
    public function terminateCredentialConnections(array $credentials): void
    {
        $now = hrtime(true);

        foreach ($credentials as $credential) {
            $this->revokedCredentials[$credential] = $now;
            $this->refuseDeclined($credential);
        }

        $credentials = array_flip($credentials);

        $this->terminateBound(fn (array $binding): bool => $binding['credential'] !== null && isset($credentials[$binding['credential']]));
    }

    /**
     * The same error pusher-js gets for a refused authorization, so the client
     * stops waiting on the subscription and can tell the user.
     */
    private function refuseDeclined(string $credential): void
    {
        foreach ($this->declined[$credential] ?? [] as $socketId => $declined) {
            if (! isset($this->openedAt[$socketId])) {
                continue;
            }

            foreach (array_keys($declined['channels']) as $channelName) {
                $declined['connection']->send(json_encode([
                    'event' => 'pusher:subscription_error',
                    'channel' => $channelName,
                    'data' => json_encode(['type' => 'AuthError', 'error' => 'The session has ended.', 'status' => 403]),
                ]));
            }
        }

        unset($this->declined[$credential]);
    }

    /**
     * @param callable(array{user: ?int, credential: ?string}): bool $matches
     */
    private function terminateBound(callable $matches): void
    {
        foreach ($this->socketBindings as $socketId => $bindings) {
            foreach ($bindings as $channelName => $binding) {
                if ($matches($binding)) {
                    if ($connection = $this->find($channelName)?->connections()[$socketId] ?? null) {
                        $this->terminate($connection);
                    }

                    break;
                }
            }
        }
    }

    public function unsubscribeFromAllChannels(ConnectionInterface $connection): PromiseInterface
    {
        // Remove connection from channels.
        $this->getChannels()->then(function (array $channels) use ($connection): void {
            /** @var Channel $channel */
            foreach ($channels as $channel) {
                $channel->unsubscribe($connection);

                if (! $channel->hasConnections()) {
                    unset($this->channels[$channel->getName()]);
                }
            }
        });

        /** @phpstan-ignore-next-line */
        unset($this->socketUsers[$connection->socketId], $this->socketChannels[$connection->socketId], $this->openedAt[$connection->socketId], $this->clientEvents[$connection->socketId], $this->socketBindings[$connection->socketId]);

        return $this->createFulfilledPromise(true);
    }

    public function connectionOpened(ConnectionInterface $connection): void
    {
        /** @phpstan-ignore-next-line */
        $this->openedAt[$connection->socketId] = hrtime(true);
    }

    /**
     * Call it once per event: it counts the event too.
     */
    public function exceedsClientEventRate(ConnectionInterface $connection): bool
    {
        /** @phpstan-ignore-next-line */
        $socketId = $connection->socketId;
        $now = $this->now();
        $last = $this->clientEvents[$socketId] ?? ['left' => $this->maxClientEventsPerSecond, 'at' => $now];
        $regained = ($now - $last['at']) / 1_000_000_000 * $this->maxClientEventsPerSecond;
        $left = min($this->maxClientEventsPerSecond, $last['left'] + $regained);
        $exceeds = $left < 1;

        $this->clientEvents[$socketId] = ['left' => $exceeds ? $left : $left - 1, 'at' => $now];

        return $exceeds;
    }

    /**
     * In nanoseconds, which on 32-bit PHP is a float.
     */
    protected function now(): int|float
    {
        return hrtime(true);
    }

    public function terminateUserConnections(int $userId): void
    {
        $this->terminatedAt[$userId] = hrtime(true);

        foreach ($this->find("private-user=$userId")?->connections() ?? [] as $connection) {
            $this->terminate($connection);
        }

        $this->terminateBound(fn (array $binding): bool => $binding['user'] === $userId);
    }

    /**
     * Forget cutoffs older than every open socket: only a socket opened before
     * them could hold a signature they'd refuse.
     */
    public function pruneTerminations(): void
    {
        $oldest = $this->openedAt ? min($this->openedAt) : PHP_INT_MAX;
        $cutoff = max($oldest, hrtime(true) - self::REVOKED_HORIZON);

        $this->terminatedAt = array_filter($this->terminatedAt, fn (int $at): bool => $at >= $oldest);
        $this->revokedCredentials = array_filter($this->revokedCredentials, fn (int $at): bool => $at >= $cutoff);

        foreach ($this->declined as $credential => $sockets) {
            $sockets = array_intersect_key($sockets, $this->openedAt);

            if ($sockets && isset($this->revokedCredentials[$credential])) {
                $this->declined[$credential] = $sockets;
            } else {
                unset($this->declined[$credential]);
            }
        }
    }

    private function openedBeforeTermination(ConnectionInterface $connection, ?int $userId): bool
    {
        if ($userId === null || ! isset($this->terminatedAt[$userId])) {
            return false;
        }

        /** @phpstan-ignore-next-line */
        return ($this->openedAt[$connection->socketId] ?? 0) <= $this->terminatedAt[$userId];
    }

    /**
     * Close code 4200 makes pusher-js reconnect at once, on a new socket: a
     * session that is still valid authorizes again, a revoked one is refused.
     */
    private function terminate(ConnectionInterface $connection): void
    {
        // Before the stream closes, so the socket is out of every broadcast list
        // and the forum's channel listing.
        /** @phpstan-ignore-next-line */
        foreach (array_keys($this->socketChannels[$connection->socketId] ?? []) as $name) {
            $this->unsubscribeFromChannel($connection, $name, new stdClass());
        }

        /** @phpstan-ignore-next-line Ratchet's interface omits the close code its connections take. */
        $connection->close(4200);
    }

    public function findOrCreate(string $channel): ?Channel
    {
        if (! $this->has($channel)) {
            $class = $this->getChannelClass($channel);

            $this->channels[$channel] = new $class($channel);
        }

        return $this->find($channel);
    }

    private function getChannelClass(string $channelName): string
    {
        if (Str::startsWith($channelName, 'private-')) {
            return PrivateChannel::class;
        }

        if (Str::startsWith($channelName, 'presence-')) {
            return PresenceChannel::class;
        }

        return Channel::class;
    }

    public function updateConnectionInChannels(ConnectionInterface $connection): PromiseInterface
    {
        return $this->getChannels()
            ->then(function ($channels) use ($connection): bool {
                /** @var Channel $channel */
                foreach ($channels as $channel) {
                    if ($channel->hasConnection($connection)) {
                        $channel->saveConnection($connection);
                    }
                }

                return true;
            });
    }

    public function userJoinedPresenceChannel(ConnectionInterface $connection, stdClass $user, string $channel, stdClass $payload): PromiseInterface
    {
        /** @phpstan-ignore-next-line */
        $this->users[$channel][$connection->socketId] = json_encode($user);

        $sockets = $this->userSockets["{$channel}:{$user->user_id}"] ?? [];

        /** @phpstan-ignore-next-line */
        if (! in_array($connection->socketId, $sockets, true)) {
            /** @phpstan-ignore-next-line */
            $this->userSockets["{$channel}:{$user->user_id}"][] = $connection->socketId;
        }

        return $this->createFulfilledPromise(true);
    }

    public function userLeftPresenceChannel(ConnectionInterface $connection, stdClass $user, string $channel): PromiseInterface
    {
        /** @phpstan-ignore-next-line */
        unset($this->users[$channel][$connection->socketId]);

        if ($this->users[$channel] === []) {
            unset($this->users[$channel]);
        }

        $deletableSocketKey = array_search(
            /** @phpstan-ignore-next-line */
            $connection->socketId,
            $this->userSockets["{$channel}:{$user->user_id}"]
        );

        if ($deletableSocketKey !== false) {
            unset($this->userSockets["{$channel}:{$user->user_id}"][$deletableSocketKey]);

            if (count($this->userSockets["{$channel}:{$user->user_id}"]) === 0) {
                unset($this->userSockets["{$channel}:{$user->user_id}"]);
            }
        }

        return $this->createFulfilledPromise(true);
    }

    public function getChannelMembers(string $channel): PromiseInterface
    {
        $members = $this->users[$channel] ?? [];

        /** @phpstan-ignore-next-line */
        $members = collect($members)->map(function ($user) {
            return json_decode($user);
        })->unique('user_id')->toArray();

        return $this->createFulfilledPromise($members);
    }

    public function getChannelsMembersCount(array $channelNames): PromiseInterface
    {
        $results = collect($channelNames)
            ->reduce(function ($results, $channel) {
                $results[$channel] = isset($this->users[$channel])
                    ? count($this->users[$channel])
                    : 0;

                return $results;
            }, []);

        return $this->createFulfilledPromise($results);
    }

    public function getMemberSockets(int|string $userId, string $channel): PromiseInterface
    {
        return $this->createFulfilledPromise($this->userSockets["$channel:$userId"] ?? []);
    }

    public function getChannelMember(ConnectionInterface $connection, string $channel): PromiseInterface
    {
        return $this->createFulfilledPromise(
            /** @phpstan-ignore-next-line */
            $this->users[$channel][$connection->socketId] ?? null
        );
    }
}
