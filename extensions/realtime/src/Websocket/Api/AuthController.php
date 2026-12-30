<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Api;

use Flarum\Api\ApiKey;
use Flarum\Http\Exception\InvalidParameterException;
use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Pusher\Pusher;

/**
 * Signs a client's subscription to a websocket channel, once the
 * {@link ChannelRegistry} says the actor may join it.
 *
 * This only routes: it parses the channel name into a type, a subject and an
 * optional id, and hands those to the registry. Which channels exist, whether each
 * takes an id, and what each one requires, lives there — including realtime's
 * own, which are registered from `extend.php` like any extension's.
 */
class AuthController implements RequestHandlerInterface
{
    /**
     * A hyphenated subject needs no special case (`private-index-typing-tag={id}`
     * and `private-typing-activity` used to). The id is optional in the pattern;
     * whether a given channel requires or forbids one is the registry's call.
     *
     * There is one spelling of each id: the websocket server and whoever pushes to
     * the channel know it by its exact name, so `=01` would be another channel.
     */
    private const CHANNEL = '~^(?<type>private|presence)-(?<subject>[a-zA-Z][a-zA-Z0-9-]*)(?:=(?<id>[1-9][0-9]*))?\z~';

    public function __construct(
        protected Pusher $pusher,
        protected ChannelRegistry $registry,
        protected PresenceChannelAuthorizer $presenceAuthorizer
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $attributes = $request->getParsedBody();

        $channel = Arr::get($attributes, 'channel_name');
        $socketId = Arr::get($attributes, 'socket_id');

        if (! is_string($channel) || $channel === '') {
            throw new InvalidParameterException('channel_name must be a non-empty string');
        }

        // Pusher::authorizeChannel() throws on any other format.
        if (! is_string($socketId) || ! preg_match('~\A\d+\.\d+\z~', $socketId)) {
            throw new InvalidParameterException('socket_id must be two numbers joined by a dot');
        }

        if (! preg_match(self::CHANNEL, $channel, $m)) {
            return new EmptyResponse(403);
        }

        $actor = RequestUtil::getActor($request);
        $subject = $m['subject'];
        $id = isset($m['id']) ? filter_var($m['id'], FILTER_VALIDATE_INT) : null;

        // Too large for an integer. Casting would turn every such name into the
        // same id.
        if ($id === false) {
            return new EmptyResponse(403);
        }

        $data = $m['type'] === ChannelRegistry::PRIVATE
            ? $this->authorizePrivate($request, $actor, $subject, $id)
            : $this->authorizePresence($request, $actor, $subject, $id);

        if ($data === false) {
            return new EmptyResponse(403);
        }

        // Pusher takes a failed encoding for no data at all, and would sign the
        // subscription without the user and credential.
        $data = $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR);
        $body = $this->pusher->authorizeChannel($channel, $socketId, $data);

        return new JsonResponse(json_decode($body, true));
    }

    /**
     * What to sign into the subscription, or false to refuse it.
     *
     * The websocket server needs the user and credential to drop the socket once the
     * user is logged out or this token is gone. A guest has neither.
     *
     * @return array<string, mixed>|false|null
     */
    private function authorizePrivate(ServerRequestInterface $request, User $actor, string $subject, ?int $id): array|false|null
    {
        if (! $this->registry->authorizePrivate($subject, $actor, $id)) {
            return false;
        }

        return $actor->isGuest() ? null : ['user' => $actor->id, ...$this->credential($request)];
    }

    /**
     * What to sign into the subscription, or false to refuse it.
     *
     * A presence channel publishes a member list keyed by user id, so there is
     * nothing to put in it for a guest. The registry is consulted before the guards
     * so that they only ever run for channels that exist.
     *
     * @return array<string, mixed>|false
     */
    private function authorizePresence(ServerRequestInterface $request, User $actor, string $subject, ?int $id): array|false
    {
        if ($actor->isGuest()
            || ! $this->registry->accepts(ChannelRegistry::PRESENCE, $subject, $id)
            || ! $this->presenceAuthorizer->authorize($subject, $actor)) {
            return false;
        }

        $member = $this->registry->authorizePresence($subject, $actor, $id);

        if ($member === null) {
            return false;
        }

        // The websocket server keeps the credential from the other members.
        return [
            'user_id' => (string) $actor->id,
            'user_info' => $member,
            ...$this->credential($request),
        ];
    }

    /**
     * @return array{token: ?int}|array{apiKey: int}
     */
    private function credential(ServerRequestInterface $request): array
    {
        $apiKey = $request->getAttribute('apiKey');

        return $apiKey instanceof ApiKey
            ? ['apiKey' => $apiKey->id]
            : ['token' => RequestUtil::getAccessToken($request)?->id];
    }
}
