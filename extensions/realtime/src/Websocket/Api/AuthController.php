<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Api;

use Flarum\Api\ApiKey;
use Flarum\Database\IntegerKey;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Http\Exception\InvalidParameterException;
use Flarum\Http\RequestUtil;
use Flarum\Realtime\Push\Payload\Generator;
use Flarum\Realtime\Websocket\TypingActivity;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Pusher\Pusher;

class AuthController implements RequestHandlerInterface
{
    // A channel's subject names the method that checks it, so it must not be
    // able to name any other.
    private const array PRIVATE_CHANNELS = ['user', 'typing', 'typingIdentified', 'privateMessageTyping', 'privateMessageTypingIdentified'];
    private const array PRESENCE_CHANNELS = ['online'];

    private User $actor;

    public function __construct(
        protected Pusher $pusher,
        protected Generator $generator,
        protected PresenceChannelAuthorizer $presenceAuthorizer,
        protected SettingsRepositoryInterface $settings,
        protected ExtensionManager $extensions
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

        $this->actor = RequestUtil::getActor($request);
        // The websocket server needs it to drop the socket once the user is logged
        // out or this token is gone.
        $binding = $this->actor->isGuest() ? null : json_encode(['user' => $this->actor->id, ...$this->credential($request)]);

        if ($channel === TypingActivity::CHANNEL) {
            if ($this->typingActivity()) {
                $body = $this->pusher->authorizeChannel($channel, $socketId, $binding);

                return new JsonResponse(json_decode($body, true));
            }

            return new EmptyResponse(403);
        }

        if (preg_match('~^private-index-typing-tag=(?<id>[1-9][0-9]*)\z~', $channel, $m)) {
            if ($this->indexTypingTag((int) $m['id'])) {
                $body = $this->pusher->authorizeChannel($channel, $socketId, $binding);

                return new JsonResponse(json_decode($body, true));
            }

            return new EmptyResponse(403);
        }

        if (preg_match('~^private-(?<subject>[a-zA-Z]+)=(?<id>[1-9][0-9]*)\z~', $channel, $m)) {
            if (in_array($m['subject'], self::PRIVATE_CHANNELS, true) && $this->{$m['subject']}((int) $m['id'])) {
                $body = $this->pusher->authorizeChannel($channel, $socketId, $binding);

                return new JsonResponse(json_decode($body, true));
            }
        }

        if (preg_match('~^presence-(?<subject>[a-z-]+)\z~', $channel, $m)) {
            if (! $this->actor->isGuest() && in_array($m['subject'], self::PRESENCE_CHANNELS, true)
                && $this->presenceAuthorizer->authorize($m['subject'], $this->actor)
            ) {
                $payload = $this->{$m['subject']}($this->actor);

                // Only if the method returns anything, will we allow authentication.
                if ($payload) {
                    // The websocket server keeps the credential from the other members.
                    $body = $this->pusher->authorizeChannel(
                        $channel,
                        $socketId,
                        json_encode([
                            'user_id' => (string) $this->actor->id,
                            'user_info' => $payload,
                            ...$this->credential($request),
                        ])
                    );

                    return new JsonResponse(json_decode($body, true));
                }
            }
        }

        return new EmptyResponse(403);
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

    protected function user(int $id): bool
    {
        return ! $this->actor->isGuest() && $this->actor->id === $id;
    }

    protected function typing(int $id): bool
    {
        return IntegerKey::fits(new Discussion, $id)
            && Discussion::whereVisibleTo($this->actor)->where('id', $id)->exists();
    }

    protected function privateMessageTyping(int $id): bool
    {
        return $this->extensions->isEnabled('flarum-messages')
            && IntegerKey::fits(new \Flarum\Messages\Dialog, $id)
            && \Flarum\Messages\Dialog::whereVisibleTo($this->actor)->where('id', $id)->exists();
    }

    /**
     * Authorize the channel naming members who type in a private conversation while
     * hiding their online status: the conversation's members who hold core's
     * `user.viewLastSeenAt`, the override for that preference. See
     * {@link \Flarum\Realtime\Websocket\Message\Message::relayDialogTyping()}.
     */
    protected function privateMessageTypingIdentified(int $id): bool
    {
        return $this->actor->hasPermission('user.viewLastSeenAt')
            && $this->privateMessageTyping($id);
    }

    /**
     * Authorize the channel that discloses who is typing while hiding their online
     * status. `user.viewLastSeenAt` is core's override for the `discloseOnline`
     * preference, so it gates this too — plus the ordinary requirements for seeing
     * the typing indicator at all, since this channel carries nothing else.
     *
     * Doing it here means the permission is evaluated once per subscription, against
     * a real actor in a normal request, rather than per event inside the websocket
     * server. See {@link \Flarum\Realtime\Websocket\Message\Message::relayTyping()}.
     */
    protected function typingIdentified(int $id): bool
    {
        if (! $this->settings->get('flarum-realtime.typing-indicator')
            || ! $this->actor->hasPermission('user.viewLastSeenAt')
            || ! IntegerKey::fits(new Discussion, $id)) {
            return false;
        }

        $discussion = Discussion::whereVisibleTo($this->actor)->find($id);

        return $discussion !== null
            && $this->actor->can('flarum-realtime.view-who-types', $discussion);
    }

    /**
     * Authorize the forum-wide typing feed. What each subscriber then receives
     * is narrowed further, per event, by {@link TypingActivity}.
     */
    protected function typingActivity(): bool
    {
        return ! $this->actor->isGuest()
            && $this->settings->get('flarum-realtime.typing-indicator')
            && $this->actor->hasPermission('flarum-realtime.view-all-typing');
    }

    /**
     * Authorize a restricted-tag index-typing channel: the actor may listen iff
     * they can see the tag, and discussions at all: the tags extension refuses
     * `viewForum` to those who see fewer tags than a discussion must have.
     */
    protected function indexTypingTag(int $id): bool
    {
        return $this->extensions->isEnabled('flarum-tags')
            && $this->actor->can('viewForum')
            && IntegerKey::fits(new \Flarum\Tags\Tag, $id)
            && \Flarum\Tags\Tag::whereVisibleTo($this->actor)->where('id', $id)->exists();
    }

    protected function online(User $actor): array
    {
        // @todo It returns []
        $generate = $this->generator;

        return [
            'displayName' => $actor->display_name
        ];
    }
}
