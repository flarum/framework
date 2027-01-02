<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Api;

use Flarum\User\User;
use Psr\Log\LoggerInterface;

/**
 * The channels clients may subscribe to, and how each one is authorized.
 *
 * A channel name is `{private|presence}-{subject}[={id}]`. The id is there exactly
 * when the channel is registered as scoped, so a client can't multiply a
 * forum-wide channel by appending ids to it.
 *
 * To add a condition to a presence channel someone else registered, see
 * {@link PresenceChannelAuthorizer}.
 */
class ChannelRegistry
{
    public const PRIVATE = 'private';
    public const PRESENCE = 'presence';

    /**
     * Pusher reserves `private-encrypted-` for end-to-end encrypted channels.
     */
    public const SUBJECT_PATTERN = '(?!encrypted-)[a-zA-Z][a-zA-Z0-9-]*';

    /**
     * @var array<string, array<string, array{scoped: bool, clientEvents: bool, authorize: callable}>>
     */
    protected array $channels = [self::PRIVATE => [], self::PRESENCE => []];

    /**
     * Subjects registered more than once. Neither registration is used, so that no
     * channel gets another's permissions.
     *
     * @var array<string, array<string, true>>
     */
    protected array $conflicted = [self::PRIVATE => [], self::PRESENCE => []];

    public function __construct(
        protected LoggerInterface $logger
    ) {
    }

    /**
     * @param callable(User $actor, ?int $id): bool $authorize
     */
    public function addPrivate(string $subject, callable $authorize, bool $scoped = true, bool $clientEvents = false): void
    {
        $this->add(self::PRIVATE, $subject, $authorize, $scoped, $clientEvents);
    }

    /**
     * @param callable(User $actor, ?int $id): (array<string, mixed>|false|null) $authorize
     */
    public function addPresence(string $subject, callable $authorize, bool $scoped = true, bool $clientEvents = false): void
    {
        $this->add(self::PRESENCE, $subject, $authorize, $scoped, $clientEvents);
    }

    /**
     * Whether a channel of this name exists.
     */
    public function accepts(string $type, string $subject, ?int $id): bool
    {
        if (isset($this->conflicted[$type][$subject])) {
            $this->logger->error(
                "[realtime] The $type channel subject \"$subject\" is registered more than once. "
                .'It refuses every subscription until only one registration is left.'
            );

            return false;
        }

        $channel = $this->channels[$type][$subject] ?? null;

        return $channel !== null && $channel['scoped'] === ($id !== null);
    }

    /**
     * Guests reach the callback: it decides whether they may subscribe.
     */
    public function authorizePrivate(string $subject, User $actor, ?int $id): bool
    {
        return $this->accepts(self::PRIVATE, $subject, $id)
            && ($this->channels[self::PRIVATE][$subject]['authorize'])($actor, $id) === true;
    }

    /**
     * The member data to publish for the actor, or null if they may not join. Only a
     * non-empty array admits them.
     *
     * @return array<string, mixed>|null
     */
    public function authorizePresence(string $subject, User $actor, ?int $id): ?array
    {
        if (! $this->accepts(self::PRESENCE, $subject, $id)) {
            return null;
        }

        $data = ($this->channels[self::PRESENCE][$subject]['authorize'])($actor, $id);

        return is_array($data) && $data !== [] ? $data : null;
    }

    /**
     * Whether subscribers may send each other `client-` events on a channel. The
     * websocket server doesn't know a channel registered since it was started, and
     * refuses them there.
     */
    public function relaysClientEvents(string $channelName): bool
    {
        return preg_match('~^(private|presence)-('.self::SUBJECT_PATTERN.')(=[0-9]+)?\z~', $channelName, $m) === 1
            && ! isset($this->conflicted[$m[1]][$m[2]])
            && ($this->channels[$m[1]][$m[2]]['clientEvents'] ?? false);
    }

    protected function add(string $type, string $subject, callable $authorize, bool $scoped, bool $clientEvents): void
    {
        if (isset($this->channels[$type][$subject])) {
            $this->conflicted[$type][$subject] = true;
        }

        $this->channels[$type][$subject] = ['scoped' => $scoped, 'clientEvents' => $clientEvents, 'authorize' => $authorize];
    }
}
