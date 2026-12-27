<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Database\Eloquent\Collection;
use Flarum\Discussion\Discussion;
use Flarum\Gdpr\Data\Discussions;
use Flarum\Gdpr\Data\Posts;
use Flarum\Gdpr\Models\Export;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Notification\Notification;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PhpZip\ZipFile;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\Mime\Email;

class ExportTest extends TestCase
{
    use InteractsWithGdpr;
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();
        $this->extension('flarum-gdpr');

        $this->setting('mail_driver', 'log');
        $this->setting('forum_title', 'Flarum Test');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'anon', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'anon@machine.local', 'is_email_confirmed' => 0, 'anonymized' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'moderateExport', 'group_id' => 4],
            ],
            'gdpr_exports' => [],
            'notifications' => [],
        ]);
    }

    public function tearDown(): void
    {
        parent::tearDown();

        $this->getStorageFilesystem()->delete($this->getStorageFilesystem()->allFiles());
    }

    protected function makeExportRequest(int $actorId = 2, int $userId = 2): ResponseInterface
    {
        return $this->send(
            $this->request(
                'POST',
                '/api/gdpr-exports',
                [
                    'authenticatedAs' => $actorId,
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'userId' => $userId,
                            ],
                        ],
                    ],
                ]
            )->withAttribute('bypassCsrfToken', true)
        );
    }

    protected function getNotificationsForExport(Export $export): Collection
    {
        return Notification::query()
            ->where('type', 'gdprExportAvailable')
            ->where('subject_id', $export->id)
            ->get();
    }

    protected function getExportRecordFor(int $userId): ?Export
    {
        return Export::query()
            ->where('user_id', $userId)
            ->first();
    }

    protected function getStorageFilesystem(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('gdpr-export');
    }

    #[Test]
    public function guests_cannot_request_export_data()
    {
        $response = $this->send(
            $this->request(
                'POST',
                '/api/gdpr-exports',
                [
                    'json' => [
                        'data' => [],
                    ],
                ]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(401, $response->getStatusCode());
    }

    #[Test]
    public function users_can_request_export_own_data()
    {
        $response = $this->makeExportRequest();

        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $this->assertEquals(2, $export->user_id);
        $this->assertEquals(2, $export->actor_id);
    }

    #[Test]
    public function users_cannot_request_export_other_users_data()
    {
        $response = $this->makeExportRequest(2, 3);

        $this->assertEquals(403, $response->getStatusCode());

        $export = $this->getExportRecordFor(3);
        $this->assertNull($export);

        $export = $this->getExportRecordFor(2);
        $this->assertNull($export);
    }

    #[Test]
    public function moderators_can_request_export_other_users_data()
    {
        // Perform an activity as the user, so that an access token is generated for them

        $response = $this->send(
            $this->request(
                'get',
                '/api/users/2',
                [
                    'authenticatedAs' => 2,

                ]
            )
        );

        $response = $this->makeExportRequest(3, 2);

        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $this->assertEquals(2, $export->user_id);
        $this->assertEquals(3, $export->actor_id);

        $this->notification_is_created_after_requesting_export_data(3, 2);

        $this->zip_file_contains_expected_files(3, 2);
    }

    #[Test]
    public function moderators_cannot_export_an_administrators_data()
    {
        $response = $this->makeExportRequest(3, 1);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertNull($this->getExportRecordFor(1));
    }

    #[Test]
    public function administrators_can_export_another_administrators_data()
    {
        $this->prepareDatabase([
            User::class => [
                ['id' => 5, 'username' => 'admin2', 'email' => 'admin2@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 5, 'group_id' => 1],
            ],
        ]);

        $this->assertEquals(201, $this->makeExportRequest(1, 5)->getStatusCode());
        $this->assertNotNull($this->getExportRecordFor(5));
    }

    #[Test]
    public function user_is_emailed_when_someone_else_exports_their_data()
    {
        $sent = $this->captureEmails();

        $this->assertEquals(201, $this->makeExportRequest(3, 2)->getStatusCode());

        $toUser = array_values(array_filter((array) $sent, fn (Email $email): bool => $email->getTo()[0]->getAddress() === 'normal@machine.local'));

        $this->assertCount(1, $toUser);
        $this->assertSame('Your data has been exported', $toUser[0]->getSubject());
        $this->assertStringContainsString('A moderator or administrator of Flarum Test', $toUser[0]->getTextBody());

        $body = $toUser[0]->getTextBody().$toUser[0]->getHtmlBody();
        $this->assertStringNotContainsString('/gdpr/export/', $body, 'The download link belongs to whoever asked for the export.');
        $this->assertStringNotContainsString('moderator@machine.local', $body);
    }

    #[Test]
    public function user_with_a_bounced_email_is_not_emailed_when_bounces_are_suppressed()
    {
        $this->setting('mail_suppress_bounced', true);
        $sent = $this->captureEmails();
        User::query()->whereKey(2)->update(['email_bounced_at' => Carbon::now()]);

        $this->assertEquals(201, $this->makeExportRequest(3, 2)->getStatusCode());

        $this->assertSame(['moderator@machine.local'], $this->recipients($sent));
    }

    #[Test]
    public function user_is_emailed_even_when_the_requester_cannot_be()
    {
        $sent = $this->captureEmails(failFor: 'moderator@machine.local');

        $this->makeExportRequest(3, 2);

        $this->assertSame(['normal@machine.local'], $this->recipients($sent));
    }

    #[Test]
    public function export_is_delivered_even_when_the_user_cannot_be_emailed()
    {
        $sent = $this->captureEmails(failFor: 'normal@machine.local');

        $this->assertEquals(201, $this->makeExportRequest(3, 2)->getStatusCode());

        $this->assertSame(['moderator@machine.local'], $this->recipients($sent));
    }

    #[Test]
    #[TestWith([3, 2, true])]
    #[TestWith([3, 1, false])]
    #[TestWith([1, 3, true])]
    #[TestWith([2, 3, false])]
    public function export_control_matches_who_may_export(int $actorId, int $userId, bool $expected)
    {
        $response = $this->send($this->request('GET', "/api/users/$userId", ['authenticatedAs' => $actorId]));

        $this->assertSame($expected, json_decode((string) $response->getBody(), true)['data']['attributes']['canModerateExports']);
    }

    #[Test]
    public function user_is_not_told_about_their_own_export()
    {
        $sent = $this->captureEmails();

        $this->assertEquals(201, $this->makeExportRequest(2, 2)->getStatusCode());

        $this->assertSame(['Data export available'], array_map(fn (Email $email) => $email->getSubject(), (array) $sent));
    }

    /**
     * @return \ArrayObject<int, Email>
     */
    protected function captureEmails(?string $failFor = null): \ArrayObject
    {
        $sent = new \ArrayObject();

        $this->app()->getContainer()->make('events')->listen(MessageSending::class, function (MessageSending $event) use ($sent, $failFor): void {
            if ($event->message->getTo()[0]->getAddress() === $failFor) {
                throw new RuntimeException('Mailbox unavailable.');
            }

            $sent->append($event->message);
        });

        return $sent;
    }

    /**
     * @param \ArrayObject<int, Email> $sent
     * @return string[]
     */
    protected function recipients(\ArrayObject $sent): array
    {
        return array_map(fn (Email $email) => $email->getTo()[0]->getAddress(), (array) $sent);
    }

    #[Test]
    public function notification_is_created_after_requesting_export_data(int $actorId = 2, int $userId = 2)
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $notifications = $this->getNotificationsForExport($export);
        $this->assertCount(1, $notifications);

        $this->assertEquals($userId, $notifications[0]->from_user_id);

        if ($actorId === $userId) {
            $this->assertEquals(2, $notifications[0]->user_id);
        } else {
            $this->assertEquals(3, $notifications[0]->user_id);
        }
    }

    #[Test]
    public function export_is_created_after_requesting_export_data()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $user = User::query()->where('id', 2)->first();
        $export = $this->getExportRecordFor(2);

        $this->assertEquals(2, $export->user_id);

        $fileName = $export->file;

        $this->assertEquals(2, $export->user_id);
        $this->assertStringStartsWith("data-export-{$user->username}", $fileName);
    }

    #[Test]
    public function export_file_exists_in_storage()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $this->assertTrue($this->getStorageFilesystem()->exists("export-{$export->id}.zip"), 'Export file does not exist in storage.');
    }

    #[Test]
    public function authenticated_user_can_retrieve_export_file_via_controller()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $fileName = $export->file;
        $response = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/'.$fileName,
                ['authenticatedAs' => 2]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());
        $data = $response->getBody()->getContents();
        $this->assertNotEmpty($data);
    }

    #[Test]
    public function unauthenticated_user_can_retrieve_export_file_via_controller()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $fileName = $export->file;
        $response = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/'.$fileName,
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());
        $data = $response->getBody()->getContents();
        $this->assertNotEmpty($data);
    }

    #[Test]
    public function download_records_audit_metadata()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);
        $this->assertNull($export->downloaded_at);
        $this->assertNull($export->downloaded_ip);
        $this->assertNull($export->downloaded_user_agent);

        $response = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/'.$export->file,
                ['authenticatedAs' => 2]
            )->withHeader('User-Agent', 'TestAgent/1.0')->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());

        $export->refresh();

        $this->assertNotNull($export->downloaded_at);
        $this->assertNotNull($export->downloaded_ip);
        $this->assertEquals('TestAgent/1.0', $export->downloaded_user_agent);
    }

    #[Test]
    public function download_is_single_use()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);
        $fileName = $export->file;

        $first = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/'.$fileName,
                ['authenticatedAs' => 2]
            )->withAttribute('bypassCsrfToken', true)
        );
        $this->assertEquals(200, $first->getStatusCode());

        // ZIP still in storage (cron has not run); the row's downloaded_at filter
        // is what must reject the second request.
        $this->assertTrue($this->getStorageFilesystem()->exists("export-{$export->id}.zip"));

        $second = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/'.$fileName,
                ['authenticatedAs' => 2]
            )->withAttribute('bypassCsrfToken', true)
        );
        $this->assertEquals(404, $second->getStatusCode());
    }

    #[Test]
    public function expired_export_cannot_be_downloaded_even_if_zip_still_exists()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        // Simulate cron not having run yet — ZIP is on disk but the logical
        // expiry has passed.
        $export->destroys_at = Carbon::now()->subMinute();
        $export->save();
        $this->assertTrue($this->getStorageFilesystem()->exists("export-{$export->id}.zip"));

        $response = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/'.$export->file,
                ['authenticatedAs' => 2]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(404, $response->getStatusCode());
    }

    #[Test]
    public function download_with_empty_file_token_is_rejected()
    {
        // Create a row whose file has been nulled by the cleanup job. A request
        // with an empty/missing token must not match it.
        $this->makeExportRequest(2);
        $export = $this->getExportRecordFor(2);
        $export->file = null;
        $export->save();

        $response = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/',
                ['authenticatedAs' => 2]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertNotEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function long_user_agent_is_truncated_to_column_length()
    {
        $response = $this->makeExportRequest(2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $response = $this->send(
            $this->request(
                'GET',
                '/gdpr/export/'.$export->file,
                ['authenticatedAs' => 2]
            )->withHeader('User-Agent', str_repeat('A', 500))->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());

        $export->refresh();
        $this->assertEquals(255, mb_strlen($export->downloaded_user_agent));
    }

    #[Test]
    public function zip_file_contains_expected_files(int $actorId = 2, int $userId = 2)
    {
        $response = $this->makeExportRequest($actorId, $userId);
        $this->assertEquals(201, $response->getStatusCode());

        $user = User::find($userId);

        $export = $this->getExportRecordFor(2);

        $zip = new ZipFile();
        $zip->openFromString($this->getStorageFilesystem()->get("export-{$export->id}.zip"));

        $actualFiles = $zip->getListFiles();

        // Expected files without dynamic keys
        $expectedFilesStatic = ['user.json', "Flarum Test-{$user->username}.txt"];

        // Check static expected files are present
        foreach ($expectedFilesStatic as $expectedFile) {
            $this->assertTrue(in_array($expectedFile, $actualFiles), "Expected file {$expectedFile} not found in zip.");
        }

        // Check for dynamic expected files
        $accessTokenFiles = array_filter($actualFiles, function ($fileName): bool {
            return strpos($fileName, 'tokens/token-AccessToken-') === 0 && preg_match('/tokens\/token-AccessToken-\d+\.json/', $fileName);
        });

        $this->assertNotEmpty($accessTokenFiles, 'No tokens/token-AccessToken-#.json file found in zip.');

        // Create a combined list of all expected files (static + dynamic)
        $allExpectedFiles = array_merge($expectedFilesStatic, $accessTokenFiles);

        // Ensure no additional unexpected files
        foreach ($actualFiles as $actualFile) {
            $this->assertTrue(in_array($actualFile, $allExpectedFiles), "Unexpected file {$actualFile} found in zip.");
        }

        $zip->close();
    }

    #[Test]
    public function export_does_not_contain_token_secrets()
    {
        $secrets = [
            'password token' => str_repeat('p', 40),
            'second password token' => str_repeat('q', 40),
            'email token' => str_repeat('e', 40),
            'access token' => str_repeat('a', 40),
            'api key' => str_repeat('k', 40),
        ];

        $this->prepareDatabase([
            'password_tokens' => [
                ['token' => $secrets['password token'], 'user_id' => 2, 'created_at' => Carbon::now()],
                ['token' => $secrets['second password token'], 'user_id' => 2, 'created_at' => Carbon::now()],
            ],
            'email_tokens' => [
                ['token' => $secrets['email token'], 'user_id' => 2, 'email' => 'new@machine.local', 'created_at' => Carbon::now()],
            ],
            'access_tokens' => [
                ['id' => 15, 'token' => $secrets['access token'], 'user_id' => 2, 'created_at' => Carbon::now(), 'last_activity_at' => Carbon::now(), 'type' => 'session'],
            ],
            'api_keys' => [
                ['id' => 7, 'key' => $secrets['api key'], 'user_id' => 2, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->makeExportRequest(3, 2);
        $this->assertEquals(201, $response->getStatusCode());

        $export = $this->getExportRecordFor(2);

        $zip = new ZipFile();
        $zip->openFromString($this->getStorageFilesystem()->get("export-{$export->id}.zip"));

        $files = $zip->getListFiles();

        foreach ($files as $file) {
            foreach ($secrets as $name => $secret) {
                $this->assertStringNotContainsString($secret, $file, "The $name is in the name of an exported file.");
                $this->assertStringNotContainsString($secret, $zip->getEntryContents($file), "The $name is in the contents of $file.");
            }
        }

        foreach ([
            'tokens/token-PasswordToken-1.json',
            'tokens/token-PasswordToken-2.json',
            'tokens/token-EmailToken-1.json',
            'tokens/token-AccessToken-15.json',
            'tokens/token-ApiKey-7.json',
        ] as $expected) {
            $this->assertContains($expected, $files);
        }

        $zip->close();
    }

    #[Test]
    public function cannot_export_data_for_already_anonymized_user()
    {
        $response = $this->makeExportRequest(1, 4);

        $this->assertEquals(403, $response->getStatusCode());

        $export = $this->getExportRecordFor(4);
        $this->assertNull($export);

        $export = $this->getExportRecordFor(1);
        $this->assertNull($export);
    }

    #[Test]
    public function every_post_is_exported_once_when_many_share_a_timestamp()
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Imported', 'user_id' => 2, 'created_at' => Carbon::now(), 'comment_count' => 3000],
            ],
        ]);

        $now = Carbon::now();
        $this->insertMany('posts', fn (int $id): array => [
            'id' => $id, 'discussion_id' => 1, 'number' => $id, 'user_id' => 2, 'type' => 'comment', 'content' => '<t>Hi</t>', 'created_at' => $now,
        ]);

        $this->assertExportsEachOnce('posts/post-%d.json', $this->gdprDataType(Posts::class, 2)->export());
    }

    #[Test]
    public function every_discussion_is_exported_once_when_many_share_a_timestamp()
    {
        $now = Carbon::now();
        $this->insertMany('discussions', fn (int $id): array => [
            'id' => $id, 'title' => "Imported $id", 'slug' => "imported-$id", 'user_id' => 2, 'comment_count' => 1, 'created_at' => $now,
        ]);

        $this->assertExportsEachOnce('discussions/discussion-%d.json', $this->gdprDataType(Discussions::class, 2)->export());
    }

    protected function insertMany(string $table, callable $row): void
    {
        foreach (array_chunk(range(1, 3000), 100) as $ids) {
            $this->database()->table($table)->insert(array_map($row, $ids));
        }
    }

    protected function assertExportsEachOnce(string $name, array $export): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (int $id): string => sprintf($name, $id), range(1, 3000)),
            array_map(array_key_first(...), $export)
        );
    }
}
