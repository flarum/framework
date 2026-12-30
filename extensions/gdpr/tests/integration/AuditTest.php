<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Tests\integration;

use Carbon\Carbon;
use Flarum\Audit\AuditLogger;
use Flarum\Audit\Testing\BuildsAuditRequests;
use Flarum\Audit\Testing\InteractsWithAuditLog;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class AuditTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithAuditLog;
    use BuildsAuditRequests;

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpAuditLog();

        $this->extension('flarum-audit', 'flarum-gdpr');

        $this->setting('mail_driver', 'log');
        $this->setting('forum_title', 'Flarum Test');
        $this->setting('flarum-gdpr.allow-deletion', true);
        $this->setting('flarum-gdpr.allow-anonymization', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                // id 3: a moderator who can process erasures and export others' data
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                // subjects of erasure/export
                ['id' => 4, 'username' => 'user4', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user4@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'user5', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user5@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'user6', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user6@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 5, 'name_singular' => 'customgroup', 'name_plural' => 'customgroups'],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => 4],
                ['permission' => 'moderateExport', 'group_id' => 4],
            ],
            'gdpr_erasure' => [
                // confirmed, ready for an admin to process (used for deletion/anonymization)
                ['id' => 1, 'user_id' => 4, 'verification_token' => 'tok1', 'status' => 'user_confirmed', 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now()],
                ['id' => 2, 'user_id' => 5, 'verification_token' => 'tok2', 'status' => 'user_confirmed', 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now()],
                // confirmed long ago, with no processor — eligible for the scheduled (system) task
                ['id' => 3, 'user_id' => 6, 'verification_token' => 'tok3', 'status' => 'user_confirmed', 'created_at' => Carbon::now()->subDays(40), 'user_confirmed_at' => Carbon::now()->subDays(40)],
            ],
            'gdpr_exports' => [],
            'notifications' => [],
        ]);
    }

    public function tearDown(): void
    {
        try {
            parent::tearDown();

            $fs = $this->app()->getContainer()->make(Factory::class)->disk('gdpr-export');
            $fs->delete($fs->allFiles());
        } finally {
            $this->tearDownAuditLog();
        }
    }

    protected function process(int $id, string $mode): ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', "/api/user-erasure-requests/$id", [
                'authenticatedAs' => 3,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'processorComment' => 'Processed in test',
                            'processedMode' => $mode,
                        ],
                    ],
                ],
            ])
        );
    }

    #[Test]
    public function admin_processed_deletion_is_logged_with_processor_as_actor()
    {
        $response = $this->process(1, ErasureRequest::MODE_DELETION);
        $this->assertEquals(200, $response->getStatusCode());

        // The subject (user 4) was deleted.
        $this->assertNull(User::find(4));

        // Logged as a deletion, attributed to the processing admin (user 3), with processed_by in the payload.
        $this->assertLogExists('user.gdpr_deleted', [
            'user_id' => 4,
            'processed_by' => 3,
        ], 3);
        $this->assertLogExists('user.deleted', ['user_id' => 4], 3);
    }

    #[Test]
    public function admin_processed_anonymization_is_logged_with_processor_as_actor()
    {
        $response = $this->process(2, ErasureRequest::MODE_ANONYMIZATION);
        $this->assertEquals(200, $response->getStatusCode());

        // The subject (user 5) was anonymized, not deleted.
        $this->assertNotNull(User::find(5));

        $this->assertLogExists('user.gdpr_anonymized', [
            'user_id' => 5,
            'processed_by' => 3,
        ], 3);

        // These would keep the username and email that were just erased.
        $this->assertLogDoesntExist('user.username_changed');
        $this->assertLogDoesntExist('user.email_changed');
        $this->assertLogDoesntExist('user.deleted');
    }

    #[Test]
    public function admin_deleting_their_own_account_is_logged_as_the_actor()
    {
        $this->prepareDatabase([
            User::class => [
                ['id' => 7, 'username' => 'admin2', 'email' => 'admin2@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 7, 'group_id' => Group::ADMINISTRATOR_ID],
            ],
        ]);

        $response = $this->send(
            $this->request('DELETE', '/api/users/7', [
                'authenticatedAs' => 7,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());
        $this->assertNull(User::find(7));

        $this->assertLogExists('user.gdpr_deleted', [
            'user_id' => 7,
            'processed_by' => 7,
        ], 7);
        $this->assertLogExists('user.deleted', ['user_id' => 7], 7);
    }

    #[Test]
    public function system_processed_erasure_is_logged_with_no_actor()
    {
        $this->setting('flarum-gdpr.default-erasure', ErasureRequest::MODE_DELETION);

        $this->app();
        // Left behind by an earlier job in the same worker.
        AuditLogger::$actor = User::findOrFail(3);

        // Drive the scheduled task that auto-processes long-confirmed requests with no admin.
        $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $this->assertNull(User::find(6));

        // Logged with NO actor (system erasure): actor_id null, processed_by null in the payload,
        // and no IP since it ran from the scheduled task rather than an HTTP request.
        $this->assertLogExists('user.gdpr_deleted', [
            'user_id' => 6,
            'processed_by' => null,
        ], null, 0, null);
        $this->assertLogExists('user.deleted', ['user_id' => 6], null, 0, null);
    }

    #[Test]
    public function deletion_is_logged_with_the_processor_as_actor_when_an_erased_listener_fails()
    {
        // An earlier listener that throws keeps the event from GDPR's own.
        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $events->forget(Erased::class);
        $events->listen(Erased::class, fn () => throw new RuntimeException('Broken listener.'));

        // Left behind by an earlier job in the same worker.
        AuditLogger::$actor = User::findOrFail(2);

        $request = ErasureRequest::query()->findOrFail(1);
        $request->status = ErasureRequest::STATUS_PROCESSING;
        $request->processed_mode = ErasureRequest::MODE_DELETION;
        $request->processed_by = 3;
        $request->save();

        $this->app()->getContainer()->call([new ErasureJob($request), 'handle']);

        $this->assertNull(User::find(4));
        $this->assertLogExists('user.deleted', ['user_id' => 4], 3, 0, null);
    }

    #[Test]
    public function self_service_erasure_request_is_logged()
    {
        // User 2 requests erasure of their own data.
        $response = $this->send(
            $this->request('POST', '/api/user-erasure-requests', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => ['attributes' => ['reason' => 'I want to be forgotten']],
                    'meta' => ['password' => 'too-obscure'],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode());

        // Logged at request time, attributed to the requesting user.
        $this->assertLogExists('user.gdpr_erasure_requested', [
            'user_id' => 2,
        ], 2);
    }

    #[Test]
    public function erasure_confirmation_is_logged()
    {
        // Put user 4's request (id 1) back into the awaiting-confirmation state.
        $this->database()->table('gdpr_erasure')->where('id', 1)->update([
            'status' => 'awaiting_user_confirmation',
            'verification_token' => 'confirm-tok',
            'user_confirmed_at' => null,
        ]);

        $response = $this->send(
            $this->requestWithCsrfToken($this->request('POST', '/gdpr/erasure/confirm/confirm-tok', ['authenticatedAs' => 4]))
        );

        $this->assertEquals(302, $response->getStatusCode());

        $this->assertLogExists('user.gdpr_erasure_confirmed', [
            'user_id' => 4,
        ], 4);
    }

    #[Test]
    public function erasure_cancellation_is_logged()
    {
        // Request 1 belongs to user 4; they cancel it.
        $response = $this->send(
            $this->request('POST', '/api/user-erasure-requests/1/cancel', [
                'authenticatedAs' => 4,
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(204, $response->getStatusCode());

        $this->assertLogExists('user.gdpr_erasure_cancelled', [
            'user_id' => 4,
        ], 4);
    }

    #[Test]
    public function export_is_logged_with_requesting_actor()
    {
        $response = $this->send(
            $this->request('POST', '/api/gdpr-exports', [
                'authenticatedAs' => 3,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'userId' => 4,
                        ],
                    ],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode());

        // Attributed to the actor who requested the export (moderator, user 3).
        $this->assertLogExists('user.gdpr_exported', [
            'user_id' => 4,
        ], 3);
    }
}
