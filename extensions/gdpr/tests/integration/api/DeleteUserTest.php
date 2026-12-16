<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class DeleteUserTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);

        $this->extension('flarum-gdpr');
    }

    #[Test]
    public function delete_user_endpoint_is_processed_by_this_extension()
    {
        $response = $this->send(
            $this->request(
                'DELETE',
                '/api/users/2',
                [
                    'authenticatedAs' => 1,
                ]
            )
        );

        $this->assertEquals(204, $response->getStatusCode());

        $user = User::query()->where('id', 2)->with('erasureRequest')->first();
        $this->assertNotNull($user);
        $this->assertEquals("Anonymous{$user->erasureRequest->id}", $user->username);
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $user->erasureRequest->status);
    }

    #[Test]
    public function delete_user_endpoint_uses_default_when_no_mode_provided()
    {
        $response = $this->send(
            $this->request(
                'DELETE',
                '/api/users/2',
                [
                    'authenticatedAs' => 1,
                    'json' => [],
                ]
            )
        );

        $this->assertEquals(204, $response->getStatusCode());

        $user = User::query()->where('id', 2)->with('erasureRequest')->first();
        $this->assertNotNull($user);
        $this->assertEquals("Anonymous{$user->erasureRequest->id}", $user->username);
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $user->erasureRequest->status);
    }

    #[Test]
    public function delete_user_endpoint_can_be_called_with_anonymization_mode()
    {
        $response = $this->send(
            $this->request(
                'DELETE',
                '/api/users/2',
                [
                    'authenticatedAs' => 1,
                    'json' => [
                        'gdprMode' => ErasureRequest::MODE_ANONYMIZATION,
                    ],
                ]
            )
        );

        $this->assertEquals(204, $response->getStatusCode());

        $user = User::query()->where('id', 2)->with('erasureRequest')->first();
        $this->assertNotNull($user);
        $this->assertEquals("Anonymous{$user->erasureRequest->id}", $user->username);
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $user->erasureRequest->status);
    }

    #[Test]
    public function delete_user_endpoint_with_deletion_mode_not_enabled_by_default()
    {
        $response = $this->send(
            $this->request(
                'DELETE',
                '/api/users/2',
                [
                    'authenticatedAs' => 1,
                    'json' => [
                        'gdprMode' => ErasureRequest::MODE_DELETION,
                    ],
                ]
            )
        );

        $this->assertEquals(422, $response->getStatusCode());

        $data = json_decode($response->getBody()->getContents(), true);

        $this->assertEquals('validation_error', $data['errors'][0]['code']);
        $this->assertEquals('/data/attributes/mode', $data['errors'][0]['source']['pointer']);
    }

    #[Test]
    public function delete_user_endpoint_can_be_called_with_deletion_mode_enabled()
    {
        $this->setting('flarum-gdpr.allow-deletion', true);

        $response = $this->send(
            $this->request(
                'DELETE',
                '/api/users/2',
                [
                    'authenticatedAs' => 1,
                    'json' => [
                        'gdprMode' => ErasureRequest::MODE_DELETION,
                    ],
                ]
            )
        );

        $this->assertEquals(204, $response->getStatusCode());

        $user = User::query()->where('id', 2)->first();
        $this->assertNull($user);
    }

    #[Test]
    public function user_who_processed_an_erasure_can_be_deleted()
    {
        $this->setting('flarum-gdpr.allow-deletion', true);

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'processor', 'email' => 'processor@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::ADMINISTRATOR_ID],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 2, 'verification_token' => 'token', 'status' => ErasureRequest::STATUS_USER_CONFIRMED, 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send(
            $this->request('PATCH', '/api/user-erasure-requests/1', [
                'authenticatedAs' => 3,
                'json' => ['data' => ['attributes' => ['processedMode' => ErasureRequest::MODE_ANONYMIZATION]]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(3, ErasureRequest::query()->findOrFail(1)->processed_by);

        $response = $this->send(
            $this->request('DELETE', '/api/users/3', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertNull(User::query()->find(3));
        $this->assertNull(ErasureRequest::query()->findOrFail(1)->processedBy);
    }

    #[Test]
    public function admin_can_delete_their_own_account()
    {
        $this->setting('flarum-gdpr.allow-deletion', true);

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'admin2', 'email' => 'admin2@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::ADMINISTRATOR_ID],
            ],
        ]);

        $response = $this->send(
            $this->request('DELETE', '/api/users/3', [
                'authenticatedAs' => 3,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertNull(User::query()->find(3));
    }

    #[Test]
    public function invalid_erasure_mode_throws_validation_error()
    {
        $response = $this->send(
            $this->request(
                'DELETE',
                '/api/users/2',
                [
                    'authenticatedAs' => 1,
                    'json' => [
                        'gdprMode' => 'invalid-mode',
                    ],
                ]
            )
        );

        $this->assertEquals(422, $response->getStatusCode());

        $data = json_decode($response->getBody()->getContents(), true);

        $this->assertEquals('validation_error', $data['errors'][0]['code']);
        $this->assertEquals('/data/attributes/mode', $data['errors'][0]['source']['pointer']);
        $this->assertStringContainsString('invalid-mode', $data['errors'][0]['detail']);
    }

    #[Test]
    public function anonymization_scrubs_email_from_bounce_events_but_keeps_the_row()
    {
        $this->database()->table('email_bounce_events')->insert([
            'email' => 'normal@machine.local',
            'user_id' => 2,
            'type' => 'bounce',
            'reason' => 'Mailbox does not exist',
            'created_at' => \Carbon\Carbon::now(),
        ]);

        $response = $this->send(
            $this->request('DELETE', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_ANONYMIZATION],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());

        $event = \Flarum\Mail\EmailBounceEvent::where('user_id', 2)->first();

        // Row is retained (for statistics) but the PII email is scrubbed.
        $this->assertNotNull($event, 'The bounce event row should be kept.');
        $this->assertSame('', $event->email);
        $this->assertNull($event->reason);
        $this->assertEquals(2, $event->user_id);
    }

    #[Test]
    public function deletion_removes_bounce_events()
    {
        $this->setting('flarum-gdpr.allow-deletion', true);

        $this->database()->table('email_bounce_events')->insert([
            'email' => 'normal@machine.local',
            'user_id' => 2,
            'type' => 'bounce',
            'reason' => 'Mailbox does not exist',
            'created_at' => \Carbon\Carbon::now(),
        ]);

        $response = $this->send(
            $this->request('DELETE', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(0, \Flarum\Mail\EmailBounceEvent::where('user_id', 2)->count());
    }
}
