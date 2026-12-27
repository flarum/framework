<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Gdpr\Data\ErasureRequests;
use Flarum\Gdpr\Data\Exports;
use Flarum\Gdpr\Exporter;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Models\Export;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Filesystem\Factory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PhpZip\ZipFile;
use Psr\Http\Message\ResponseInterface;

class OwnRecordsTest extends TestCase
{
    use InteractsWithGdpr;
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');
        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'exporter', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'exporter@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 5, 'name_singular' => 'Exporter', 'name_plural' => 'Exporters'],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
                ['user_id' => 4, 'group_id' => 5],
            ],
            'group_permission' => [
                ['permission' => 'moderateExport', 'group_id' => 4],
                ['permission' => 'moderateExport', 'group_id' => 5],
                ['permission' => 'processErasure', 'group_id' => 4],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 2, 'verification_token' => 'secret-token', 'status' => 'user_confirmed', 'reason' => 'Forget me', 'processor_comment' => 'Moderators only', 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now(), 'confirmation_ip' => '1.2.3.4'],
            ],
            'gdpr_exports' => [
                ['id' => 1, 'user_id' => 2, 'actor_id' => 2, 'file' => 'secret-own', 'created_at' => Carbon::now(), 'destroys_at' => Carbon::now()->addDay(), 'downloaded_at' => Carbon::now(), 'downloaded_ip' => '1.2.3.4', 'downloaded_user_agent' => 'Own browser'],
                // Of the member's data, but requested and downloaded by the moderator.
                ['id' => 2, 'user_id' => 2, 'actor_id' => 3, 'file' => 'secret-moderator', 'created_at' => Carbon::now(), 'destroys_at' => Carbon::now()->addDay(), 'downloaded_at' => Carbon::now(), 'downloaded_ip' => '5.6.7.8', 'downloaded_user_agent' => 'Moderator browser'],
            ],
        ]);
    }

    #[Test]
    public function the_erasure_request_is_exported_without_internal_fields()
    {
        $export = $this->gdprDataType(ErasureRequests::class, 2)->export();

        $this->assertSame(['erasure-request.json'], array_keys($export));

        $data = json_decode($export['erasure-request.json'], true);

        $this->assertEqualsCanonicalizing(
            ['status', 'reason', 'created_at', 'user_confirmed_at', 'cancelled_at', 'processed_at', 'confirmation_ip'],
            array_keys($data)
        );
        $this->assertSame('Forget me', $data['reason']);
        $this->assertSame('1.2.3.4', $data['confirmation_ip']);
    }

    #[Test]
    public function nothing_is_exported_without_an_erasure_request()
    {
        $this->assertNull($this->gdprDataType(ErasureRequests::class, 3)->export());
    }

    #[Test]
    #[TestWith([2, true])]
    #[TestWith([3, true])]
    #[TestWith([4, false])]
    public function the_erasure_request_is_only_exported_for_those_who_may_see_it(int $actorId, bool $included)
    {
        $container = $this->app()->getContainer();

        $export = $container->make(Exporter::class)->export(User::findOrFail(2), User::findOrFail($actorId));

        $disk = $container->make(Factory::class)->disk('gdpr-export');
        $files = $disk->allFiles();
        $zip = (new ZipFile())->openFromString($disk->get("export-$export->id.zip"));
        $names = $zip->getListFiles();
        $zip->close();
        $disk->delete($files);

        $this->assertContains('user.json', $names);
        $this->assertSame($included, in_array('erasure-request.json', $names, true));
    }

    #[Test]
    public function the_erasure_request_of_an_anonymized_user_is_not_exported()
    {
        // Loaded before the erasure, as in an export that overlaps with it.
        $type = $this->gdprDataType(ErasureRequests::class, 2);

        User::query()->whereKey(2)->update(['anonymized' => true]);

        $this->assertNull($type->export());
    }

    #[Test]
    #[TestWith([2, 1, '1.2.3.4', 'Own browser'])]
    #[TestWith([3, 2, '5.6.7.8', 'Moderator browser'])]
    public function download_details_are_exported_to_whoever_requested_the_export(int $userId, int $exportId, string $ip, string $browser)
    {
        $files = $this->gdprDataType(Exports::class, $userId)->export();

        $this->assertCount(1, $files);

        $data = json_decode($files[0]["exports/export-$exportId.json"], true);

        $this->assertEqualsCanonicalizing(['created_at', 'downloaded_at', 'downloaded_ip', 'downloaded_user_agent'], array_keys($data));
        $this->assertSame($ip, $data['downloaded_ip']);
        $this->assertSame($browser, $data['downloaded_user_agent']);
    }

    #[Test]
    #[TestWith([ErasureRequest::MODE_ANONYMIZATION])]
    #[TestWith([ErasureRequest::MODE_DELETION])]
    public function erasing_clears_the_download_details_and_keeps_the_request_as_evidence(string $mode)
    {
        $response = $this->process($mode);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $own = Export::query()->find(1);
        $this->assertNull($own->downloaded_ip);
        $this->assertNull($own->downloaded_user_agent);
        $this->assertNotNull($own->downloaded_at);

        $this->assertSame('5.6.7.8', Export::query()->find(2)->downloaded_ip);

        $request = ErasureRequest::query()->find(1);
        $this->assertSame(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertSame('Forget me', $request->reason);
        $this->assertSame('1.2.3.4', $request->confirmation_ip);
    }

    #[Test]
    public function secrets_are_left_out_when_the_models_are_serialized()
    {
        $this->app();

        $this->assertArrayNotHasKey('verification_token', ErasureRequest::query()->find(1)->toArray());
        $this->assertArrayNotHasKey('file', Export::query()->find(1)->toArray());
    }

    protected function process(string $mode): ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/user-erasure-requests/1', [
                'authenticatedAs' => 3,
                'json' => ['data' => ['attributes' => ['processedMode' => $mode]]],
            ])
        );
    }
}
