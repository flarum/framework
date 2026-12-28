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
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\QueryExecuted;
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
    public function claiming_an_erasure_allows_another_users_first_request_to_be_inserted(): void
    {
        $db = $this->database();

        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Requires an InnoDB gap lock.');
        }

        // Both user rows must be committed for the second connection's foreign key check.
        $db->rollBack();
        $other = $this->app()->getContainer()->make(ConnectionFactory::class)->make($db->getConfig(), 'other');
        $userIds = [];

        try {
            $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            foreach (['first', 'second', 'admin'] as $name) {
                $userIds[] = $db->table('users')->insertGetId([
                    'username' => "erasure_$name",
                    'email' => "erasure_$name@machine.local",
                    'password' => $this->normalUser()['password'],
                    'is_email_confirmed' => 1,
                ]);
            }
            [$first, $second, $admin] = $userIds;
            $db->table('group_user')->insert(['user_id' => $admin, 'group_id' => Group::ADMINISTRATOR_ID]);
            $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $inserted = false;

            $db->listen(function (QueryExecuted $query) use ($db, $other, $first, $second, &$inserted): void {
                if ($inserted || $query->connection !== $db || $query->bindings !== [$first]
                    || ! str_contains(strtolower($query->sql), 'for update')
                    || ! str_contains($query->sql, 'gdpr_erasure')) {
                    return;
                }

                $other->table('gdpr_erasure')->insert([
                    'user_id' => $second,
                    'status' => ErasureRequest::STATUS_AWAITING_USER_CONFIRMATION,
                    'created_at' => Carbon::now(),
                ]);
                $inserted = true;
            });

            $response = $this->send($this->request('DELETE', "/api/users/$first", ['authenticatedAs' => $admin]));

            $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
            $this->assertTrue($inserted);
        } finally {
            $other->disconnect();
            $db->table('gdpr_erasure')->whereIn('user_id', $userIds)->delete();
            $db->table('users')->whereIn('id', $userIds)->delete();
            $db->beginTransaction();
        }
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
