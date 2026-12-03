<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Laminas\Diactoros\Response\EmptyResponse;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ReadOnlyModeTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Original title', 'created_at' => Carbon::now()->subDay()->toDateTimeString(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'last_post_number' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now()->subDay()->toDateTimeString(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>first post</p></t>', 'number' => 1],
            ],
        ]);
    }

    private function readOnly(bool $exemptAdmins = false): void
    {
        $this->setting('maintenance_mode', 'read_only');
        $this->setting('read_only_exempt_admins', $exemptAdmins ? '1' : '0');
    }

    private function reply(int $userId): ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => $userId,
                'json' => [
                    'data' => [
                        'attributes' => ['content' => 'A reply long enough to pass validation.'],
                        'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
                    ],
                ],
            ])
        );
    }

    private function updateDiscussion(int $userId, array $attributes): ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => $userId,
                'json' => ['data' => ['attributes' => $attributes]],
            ])
        );
    }

    private function assertRefused(ResponseInterface $response): void
    {
        $body = (string) $response->getBody();

        $this->assertSame(503, $response->getStatusCode(), $body);
        $this->assertSame('read_only_mode', json_decode($body, true)['errors'][0]['code'] ?? null, $body);
    }

    #[Test]
    public function writes_go_through_when_read_only_mode_is_off(): void
    {
        $response = $this->reply(2);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_member_cannot_reply(): void
    {
        $this->readOnly();

        $this->assertRefused($this->reply(2));
        $this->assertSame(1, Post::query()->count());
    }

    #[Test]
    public function reads_still_work_for_guests_and_members(): void
    {
        $this->readOnly();

        $this->assertSame(200, $this->send($this->request('GET', '/api/discussions'))->getStatusCode());
        $this->assertSame(200, $this->send($this->request('GET', '/api/discussions/1', ['authenticatedAs' => 2]))->getStatusCode());
    }

    #[Test]
    public function a_member_can_still_mark_a_discussion_read(): void
    {
        $this->readOnly();

        $response = $this->updateDiscussion(2, ['lastReadPostNumber' => 1]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, $this->database()->table('discussion_user')->where('user_id', 2)->value('last_read_post_number'));
    }

    #[Test]
    public function a_read_marker_cannot_carry_other_changes(): void
    {
        $this->readOnly();

        $this->assertRefused($this->updateDiscussion(2, ['lastReadPostNumber' => 1, 'title' => 'Renamed']));
        $this->assertSame('Original title', Discussion::query()->find(1)->title);
    }

    #[Test]
    public function a_member_can_still_mark_all_notifications_read(): void
    {
        $this->readOnly();

        $response = $this->send($this->request('POST', '/api/notifications/read', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_member_can_still_save_preferences_and_mark_everything_read(): void
    {
        $this->readOnly();

        $response = $this->send(
            $this->request('PATCH', '/api/users/2', [
                'authenticatedAs' => 2,
                'json' => ['data' => ['attributes' => ['preferences' => ['locale' => 'en'], 'markedAllAsReadAt' => Carbon::now()->toIso8601String()]]],
            ])
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertRefused($this->send(
            $this->request('PATCH', '/api/users/2', [
                'authenticatedAs' => 2,
                'json' => ['data' => ['attributes' => ['bio' => 'Changed']]],
            ])
        ));
    }

    #[Test]
    public function an_extension_condition_adds_to_core_s_rather_than_replacing_it(): void
    {
        $this->extend((new Extend\ReadOnlyMode())->allowUpdate('discussions.update', ['title']));
        $this->readOnly();

        $read = $this->updateDiscussion(1, ['lastReadPostNumber' => 1]);
        $renamed = $this->updateDiscussion(1, ['title' => 'Renamed']);

        $this->assertSame(200, $read->getStatusCode(), (string) $read->getBody());
        $this->assertSame(200, $renamed->getStatusCode(), (string) $renamed->getBody());
        $this->assertRefused($this->updateDiscussion(1, ['isLocked' => true]));
    }

    #[Test]
    public function by_default_administrators_are_read_only_too(): void
    {
        $this->readOnly();

        $this->assertRefused($this->updateDiscussion(1, ['title' => 'Renamed']));
        $this->assertSame('Original title', Discussion::query()->find(1)->title);
    }

    #[Test]
    public function an_administrator_can_still_turn_read_only_mode_off(): void
    {
        $this->readOnly();

        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => ['maintenance_mode' => 'none'],
            ])
        );

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('none', $this->database()->table('settings')->where('key', 'maintenance_mode')->value('value'));
    }

    #[Test]
    public function an_administrator_can_save_the_mode_with_the_advanced_page_other_settings(): void
    {
        $this->readOnly();

        // What the advanced page sends when only the exemption switch changed.
        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => ['read_only_exempt_admins' => true, 'session.lifetime' => '', 'session.tokens.session' => '3600'],
            ])
        );

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function an_administrator_s_saves_without_the_mode_are_refused(): void
    {
        $this->readOnly();

        $this->assertRefused($this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => ['forum_title' => 'Changed'],
            ])
        ));
    }

    #[Test]
    public function a_member_cannot_turn_read_only_mode_off(): void
    {
        $this->readOnly();

        $this->assertRefused($this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 2,
                'json' => ['maintenance_mode' => 'none'],
            ])
        ));
    }

    #[Test]
    public function exempt_administrators_can_make_changes(): void
    {
        $this->readOnly(exemptAdmins: true);

        $response = $this->updateDiscussion(1, ['title' => 'Renamed']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertRefused($this->reply(2));
    }

    #[Test]
    public function abilities_that_change_things_are_not_offered(): void
    {
        $this->readOnly();

        $discussion = json_decode((string) $this->send($this->request('GET', '/api/discussions/1', ['authenticatedAs' => 2]))->getBody(), true);
        $forum = json_decode((string) $this->send($this->request('GET', '/api', ['authenticatedAs' => 2]))->getBody(), true);

        $this->assertFalse($discussion['data']['attributes']['canReply']);
        $this->assertFalse($forum['data']['attributes']['canStartDiscussion']);
        $this->assertTrue($forum['data']['attributes']['canViewForum']);
        $this->assertFalse($forum['data']['attributes']['allowSignUp']);
    }

    #[Test]
    public function exempt_administrators_are_still_offered_them(): void
    {
        $this->readOnly(exemptAdmins: true);

        $discussion = json_decode((string) $this->send($this->request('GET', '/api/discussions/1', ['authenticatedAs' => 1]))->getBody(), true);

        $this->assertTrue($discussion['data']['attributes']['canReply']);
    }

    #[Test]
    public function an_extension_route_is_refused_without_opting_in(): void
    {
        $this->extend((new Extend\Routes('api'))->post('/read-only-probe', 'readOnlyProbe', ReadOnlyProbeController::class));
        $this->readOnly();

        $this->assertRefused($this->send($this->request('POST', '/api/read-only-probe', ['authenticatedAs' => 2])));
    }

    #[Test]
    public function an_extension_can_let_a_route_through(): void
    {
        $this->extend(
            (new Extend\Routes('api'))->post('/read-only-probe', 'readOnlyProbe', ReadOnlyProbeController::class),
            (new Extend\ReadOnlyMode())->allowRoute('api', 'readOnlyProbe')
        );
        $this->readOnly();

        $response = $this->send($this->request('POST', '/api/read-only-probe', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function an_extension_s_attributes_follow_the_same_rule(): void
    {
        $this->extend(
            (new Extend\ApiResource(ForumResource::class))->fields(fn () => [
                Schema\Boolean::make('canProbe')->get(fn () => true),
                Schema\Boolean::make('canViewProbes')->get(fn () => true),
                Schema\Boolean::make('canCustomRead')->get(fn () => true),
            ]),
            (new Extend\ReadOnlyMode())->keepAttribute('canCustomRead')
        );
        $this->readOnly();

        $forum = json_decode((string) $this->send($this->request('GET', '/api', ['authenticatedAs' => 2]))->getBody(), true)['data']['attributes'];

        $this->assertFalse($forum['canProbe']);
        $this->assertTrue($forum['canViewProbes']);
        $this->assertTrue($forum['canCustomRead']);
    }

    #[Test]
    public function abilities_themselves_are_unchanged(): void
    {
        $this->readOnly();
        $this->app();

        // Visibility and queued jobs check abilities such as this one to decide what to show and send.
        $this->assertTrue(User::query()->find(2)->can('reply', Discussion::query()->find(1)));
    }

    #[Test]
    public function an_administrator_still_sees_what_editing_abilities_reveal(): void
    {
        $this->readOnly();

        $user = json_decode((string) $this->send($this->request('GET', '/api/users/2', ['authenticatedAs' => 1]))->getBody(), true);

        $this->assertSame('normal@machine.local', $user['data']['attributes']['email'] ?? null);
        $this->assertFalse($user['data']['attributes']['canEdit']);
    }

    #[Test]
    public function a_member_can_still_log_out_everywhere(): void
    {
        $this->extend((new Extend\Csrf())->exemptRoute('globalLogout'));
        $this->prepareDatabase([
            'access_tokens' => [
                ['id' => 11, 'token' => 'elsewhere', 'user_id' => 2, 'created_at' => Carbon::now(), 'last_activity_at' => Carbon::now(), 'type' => 'developer'],
            ],
        ]);
        $this->readOnly();

        $response = $this->send($this->request('POST', '/global-logout', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->database()->table('access_tokens')->where('user_id', 2)->count());
    }

    #[Test]
    public function a_member_can_still_revoke_their_own_token(): void
    {
        $this->prepareDatabase([
            'access_tokens' => [
                ['id' => 10, 'token' => 'stolen', 'user_id' => 2, 'created_at' => Carbon::now(), 'last_activity_at' => Carbon::now(), 'type' => 'developer'],
            ],
        ]);
        $this->readOnly();

        $response = $this->send($this->request('DELETE', '/api/access-tokens/10', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->database()->table('access_tokens')->where('id', 10)->count());
    }

    #[Test]
    public function a_refused_html_form_says_why(): void
    {
        $this->extend((new Extend\Csrf())->exemptRoute('savePassword'));
        $this->readOnly();

        $response = $this->send(
            $this->request('POST', '/reset')->withHeader('Accept', 'text/html')->withParsedBody(['passwordToken' => 'x', 'password' => 'new-password'])
        );

        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString('read only for now', (string) $response->getBody());
    }

    #[Test]
    public function the_forum_refuses_sign_ups_but_not_log_ins(): void
    {
        $this->extend((new Extend\Csrf())->exemptRoute('login'));
        $this->readOnly();

        $register = $this->send($this->request('POST', '/register', [
            'json' => ['username' => 'newbie', 'email' => 'newbie@machine.local', 'password' => 'too-obscure'],
        ]));

        $this->assertRefused($register);

        $login = $this->send($this->request('POST', '/login', [
            'json' => ['identification' => 'normal', 'password' => 'too-obscure'],
        ]));

        $this->assertSame(200, $login->getStatusCode(), (string) $login->getBody());
    }
}

class ReadOnlyProbeController implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new EmptyResponse(204);
    }
}
