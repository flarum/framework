<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration\api;

use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Post\Post;
use Flarum\Realtime\Extend\Realtime as RealtimeExtender;
use Flarum\Realtime\Websocket\Settings;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * An extension can register its own websocket channels and have them authorized
 * against its own permission.
 *
 * The point of the exercise is the channel that is *narrower* than the discussion
 * it belongs to: `acme-readers` here is registered against a permission only some
 * of the people who can see the discussion hold. Before channels were
 * registrable, an extension had no way to obtain one and had to carry its data on
 * a channel realtime already defined — inheriting that channel's audience, which
 * for the discussion typing channel is everyone who can see the discussion,
 * guests included.
 */
final class ExtensionChannelAuthTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');

        $this->extend(
            (new RealtimeExtender())
                ->privateChannel('acme-readers', function (User $actor, int $id): bool {
                    return $actor->hasPermission('acme-readers.view')
                        && Discussion::whereVisibleTo($actor)->where('id', $id)->exists();
                })
                ->presenceChannel('acme-readers', function (User $actor, ?int $id): array|false {
                    if ($id === null || ! $actor->hasPermission('acme-readers.view')) {
                        return false;
                    }

                    return ['displayName' => $actor->display_name];
                })
        );

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(), // id 2, Members — can see the discussion, not the roster
                ['id' => 3, 'username' => 'reader', 'email' => 'reader@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'Reader', 'name_plural' => 'Readers'],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 100],
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'acme-readers.view'],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Visible', 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>x</p></t>'],
            ],
        ]);
    }

    private function authorize(string $channel, ?int $actorId): int
    {
        $options = ['json' => ['channel_name' => $channel, 'socket_id' => '123.456']];

        if ($actorId !== null) {
            $options['authenticatedAs'] = $actorId;
        }

        return $this->send(
            $this->request('POST', '/api/websocket/auth', $options)
        )->getStatusCode();
    }

    #[Test]
    public function extension_private_channel_is_authorized_by_its_own_permission(): void
    {
        $this->assertSame(200, $this->authorize('private-acme-readers=1', 3));
    }

    /**
     * The whole point: user 2 may see the discussion — and is admitted to realtime's
     * own typing channel for it — but holds no `acme-readers.view`, so the
     * extension's channel is closed to them.
     */
    #[Test]
    public function seeing_the_discussion_does_not_grant_the_extension_channel(): void
    {
        $this->assertSame(200, $this->authorize('private-typing=1', 2));
        $this->assertSame(403, $this->authorize('private-acme-readers=1', 2));
    }

    #[Test]
    public function extension_private_channel_can_exclude_guests(): void
    {
        // Guests are admitted to the discussion's typing channel, so this is a
        // narrowing the extension could not previously express.
        $this->assertSame(200, $this->authorize('private-typing=1', null));
        $this->assertSame(403, $this->authorize('private-acme-readers=1', null));
    }

    #[Test]
    public function extension_channel_still_checks_the_object(): void
    {
        // Holding the permission is not visibility of the thing it names.
        $this->assertSame(403, $this->authorize('private-acme-readers=404', 3));
    }

    /**
     * Presence channels used to be forum-wide by construction — the subject pattern
     * admitted no id — which is why a per-discussion roster could not use one.
     */
    #[Test]
    public function extension_presence_channel_can_be_scoped_to_an_object(): void
    {
        $this->assertSame(200, $this->authorize('presence-acme-readers=1', 3));
        $this->assertSame(403, $this->authorize('presence-acme-readers=1', 2));
    }

    #[Test]
    public function presence_channels_refuse_guests(): void
    {
        $this->assertSame(403, $this->authorize('presence-acme-readers=1', null));
    }

    #[Test]
    public function an_unregistered_subject_is_refused(): void
    {
        $this->assertSame(403, $this->authorize('private-acme-nothing=1', 3));
        $this->assertSame(403, $this->authorize('presence-acme-nothing', 3));
    }

    /**
     * Subjects were once resolved to methods on the controller. They come from the
     * registry now, and a name that is not registered is simply refused.
     */
    #[Test]
    public function a_controller_method_name_is_not_a_channel_name(): void
    {
        $this->assertSame(403, $this->authorize('private-handle=1', null));
        $this->assertSame(403, $this->authorize('private-handle=1', 3));

        // `online` is a presence subject, so it is not a private channel either.
        $this->assertSame(403, $this->authorize('private-online=1', null));
    }

    /**
     * `private-index-typing-tag={id}` needed its own branch in the controller
     * because the subject pattern rejected hyphens. It is an ordinary registration
     * now, so the pattern has to accept them.
     */
    #[Test]
    public function built_in_channels_still_authorize(): void
    {
        $this->assertSame(200, $this->authorize('private-user=2', 2));
        $this->assertSame(403, $this->authorize('private-user=3', 2));
        $this->assertSame(200, $this->authorize('presence-online', 2));
    }

    /**
     * `presence-online` is forum-wide. While presence names took an optional id for
     * every subject, `presence-online=1`, `presence-online=2`, … all signed for any
     * member, each a separate roster publishing their display name. A channel now
     * declares whether it takes an id, and a name of the other shape is refused.
     */
    #[Test]
    public function a_forum_wide_channel_refuses_an_id(): void
    {
        $this->assertSame(403, $this->authorize('presence-online=1', 2));
        $this->assertSame(403, $this->authorize('presence-online=2', 2));
    }

    #[Test]
    public function a_scoped_channel_refuses_a_missing_id(): void
    {
        $this->assertSame(403, $this->authorize('presence-acme-readers', 3));
        $this->assertSame(403, $this->authorize('private-acme-readers', 3));
        $this->assertSame(403, $this->authorize('private-user', 2));
    }

    /**
     * Presence guards added with authorizePresenceChannel() run only for channels
     * that exist, so a client can't make them run for arbitrary subject names.
     */
    #[Test]
    public function presence_guards_only_run_for_registered_channels(): void
    {
        $seen = [];

        $this->extend(
            (new RealtimeExtender())
                ->authorizePresenceChannel('acme-nothing', function (User $actor, string $channel) use (&$seen): bool {
                    $seen[] = $channel;

                    return true;
                })
                ->authorizePresenceChannel('online', function (User $actor, string $channel) use (&$seen): bool {
                    $seen[] = $channel;

                    return true;
                })
        );

        $this->assertSame(403, $this->authorize('presence-acme-nothing', 3));
        $this->assertSame(403, $this->authorize('presence-online=1', 3));
        $this->assertSame([], $seen);

        $this->assertSame(200, $this->authorize('presence-online', 3));
        $this->assertSame(['online'], $seen);
    }

    /**
     * The websocket server drops a socket when its session ends, by the user and
     * credential signed into each subscription. Without them here, a member who was
     * logged out would keep listening on an extension's channel.
     */
    #[Test]
    public function the_credential_is_signed_into_an_extension_private_channel(): void
    {
        $body = $this->auth('private-acme-readers=1', 3);
        $tokenId = AccessToken::query()->where('user_id', 3)->value('id');

        $this->assertNotNull($tokenId);
        $this->assertSame(json_encode(['user' => 3, 'token' => $tokenId]), $body['channel_data'] ?? null);
        $this->assertSigned('private-acme-readers=1', $body);
    }

    #[Test]
    public function the_credential_is_signed_into_an_extension_presence_channel(): void
    {
        $body = $this->auth('presence-acme-readers=1', 3);
        $tokenId = AccessToken::query()->where('user_id', 3)->value('id');

        $this->assertNotNull($tokenId);
        $this->assertSame(
            ['user_id' => '3', 'user_info' => ['displayName' => 'reader'], 'token' => $tokenId],
            json_decode($body['channel_data'], true)
        );
        $this->assertSigned('presence-acme-readers=1', $body);
    }

    /**
     * Pusher takes a failed encoding for no data, and would sign a subscription that
     * nothing ties to the user, so that it outlives their session.
     */
    #[Test]
    public function member_data_that_cannot_be_encoded_is_not_signed(): void
    {
        $this->extend(
            (new RealtimeExtender())->presenceChannel('acme-broken', fn (User $actor, int $id): array => ['displayName' => "\xB1"])
        );

        $this->assertSame(500, $this->authorize('presence-acme-broken=1', 3));
        $this->assertSame(200, $this->authorize('presence-acme-readers=1', 3));
    }

    #[Test]
    public function a_guest_admitted_by_an_extension_channel_carries_no_binding(): void
    {
        $this->extend(
            (new RealtimeExtender())->privateChannel('acme-open', fn (User $actor, int $id): bool => true)
        );

        $body = $this->auth('private-acme-open=1', null);

        $this->assertArrayHasKey('auth', $body);
        $this->assertArrayNotHasKey('channel_data', $body);
    }

    /**
     * Whoever pushes to the channel names it one way. A subscriber let in under
     * another spelling of the same id would sit in a channel of their own.
     */
    #[Test]
    #[DataProvider('otherSpellings')]
    public function an_id_that_is_not_canonical_never_reaches_the_callback(string $id): void
    {
        $seen = [];

        $this->extend(
            (new RealtimeExtender())
                ->privateChannel('acme-any', function (User $actor, int $id) use (&$seen): bool {
                    $seen[] = $id;

                    return true;
                })
                ->presenceChannel('acme-any', function (User $actor, int $id) use (&$seen): array {
                    $seen[] = $id;

                    return ['displayName' => $actor->display_name];
                })
        );

        $this->assertSame(403, $this->authorize("private-acme-any=$id", 3));
        $this->assertSame(403, $this->authorize("presence-acme-any=$id", 3));
        $this->assertSame([], $seen);

        $this->assertSame(200, $this->authorize('private-acme-any=1', 3));
        $this->assertSame([1], $seen);
    }

    public static function otherSpellings(): array
    {
        return [
            'zero' => ['0'],
            'a leading zero' => ['01'],
            'a trailing newline' => ["1\n"],
            'a sign' => ['+1'],
            'no digits' => [''],
            // Casting it to an integer gives PHP_INT_MAX, as it does for any larger one.
            'beyond an integer' => ['9223372036854775808'],
        ];
    }

    private function auth(string $channel, ?int $actorId): array
    {
        $response = $this->send($this->request('POST', '/api/websocket/auth', array_filter([
            'authenticatedAs' => $actorId,
            'json' => ['channel_name' => $channel, 'socket_id' => '123.456'],
        ])));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function assertSigned(string $channel, array $body): void
    {
        $secret = $this->app()->getContainer()->make(Settings::class)->appSecret;

        $this->assertSame(
            hash_hmac('sha256', "123.456:$channel:{$body['channel_data']}", $secret),
            explode(':', $body['auth'])[1]
        );
    }
}
