<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class DisabledErasureModesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');
        $this->setting('mail_driver', 'log');

        $confirmedAt = Carbon::now()->subDays(45);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 2, 'status' => ErasureRequest::STATUS_USER_CONFIRMED, 'created_at' => $confirmedAt, 'user_confirmed_at' => $confirmedAt],
            ],
        ]);
    }

    /**
     * As the admin page saves a switch: off is a string.
     */
    private function allow(bool $anonymization, bool $deletion): void
    {
        $this->setting('flarum-gdpr.allow-anonymization', $anonymization ? '1' : '');
        $this->setting('flarum-gdpr.allow-deletion', $deletion ? '1' : '');
    }

    private function deleteUser(array $body = []): int
    {
        return $this->send(
            $this->request('DELETE', '/api/users/2', ['authenticatedAs' => 1, 'json' => $body])
        )->getStatusCode();
    }

    private function runCommand(): void
    {
        $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);
    }

    #[Test]
    #[TestWith([ErasureRequest::MODE_ANONYMIZATION, false, true])]
    #[TestWith([ErasureRequest::MODE_DELETION, true, false])]
    public function a_user_cannot_be_deleted_with_a_disabled_mode(string $mode, bool $anonymization, bool $deletion)
    {
        $this->allow($anonymization, $deletion);
        $this->config('queue', ['driver' => 'database']);

        $this->assertEquals(422, $this->deleteUser(['gdprMode' => $mode]));
        $this->assertEquals(0, $this->database()->table('queue_jobs')->count());
        $this->assertEquals(0, User::findOrFail(2)->anonymized);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, ErasureRequest::findOrFail(1)->status);
    }

    #[Test]
    public function a_request_is_processed_with_the_mode_and_comment_that_were_validated()
    {
        $this->allow(true, false);
        $this->config('queue', ['driver' => 'database']);

        $response = $this->send($this->request('PATCH', '/api/user-erasure-requests/1', [
            'authenticatedAs' => 1,
            'json' => [
                'data.attributes.processedMode' => ErasureRequest::MODE_DELETION,
                'data.attributes.processorComment' => 'Another comment',
                'data' => [
                    'attributes' => [
                        'processedMode' => ErasureRequest::MODE_ANONYMIZATION,
                        'processorComment' => 'A comment',
                    ],
                ],
            ],
        ]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $request = ErasureRequest::findOrFail(1);
        $this->assertEquals(ErasureRequest::MODE_ANONYMIZATION, $request->processed_mode);
        $this->assertEquals('A comment', $request->processor_comment);
    }

    #[Test]
    public function a_queued_erasure_fails_if_its_mode_was_disabled_meanwhile()
    {
        $this->allow(true, false);
        $container = $this->app()->getContainer();
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_PROCESSING,
            'processed_mode' => ErasureRequest::MODE_DELETION,
            'processing_started_at' => Carbon::now(),
        ]);

        try {
            $container->call([new ErasureJob(ErasureRequest::findOrFail(1)), 'handle']);
            $this->fail('The job must fail.');
        } catch (ValidationException) {
            $this->assertNotNull(User::find(2));
            $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, ErasureRequest::findOrFail(1)->status);
        }
    }

    #[Test]
    #[TestWith([true, false, ErasureRequest::MODE_DELETION])]
    #[TestWith([false, true, ErasureRequest::MODE_ANONYMIZATION])]
    #[TestWith([false, false, ErasureRequest::MODE_ANONYMIZATION])]
    public function nothing_is_erased_by_default_when_the_default_mode_is_disabled(bool $anonymization, bool $deletion, string $default)
    {
        $this->allow($anonymization, $deletion);
        $this->setting('flarum-gdpr.default-erasure', $default);

        $this->runCommand();

        $this->assertEquals(422, $this->deleteUser());
        $this->assertEquals(0, User::findOrFail(2)->anonymized);

        $request = ErasureRequest::findOrFail(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertEquals(0, $request->auto_attempts, 'It must be processed once the mode is enabled.');
    }
}
