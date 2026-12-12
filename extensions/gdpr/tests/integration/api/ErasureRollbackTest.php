<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Gdpr\Data\Type;
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * A data type that fails must not leave the user half-erased, and the
 * request must stay open so it can be processed again.
 */
class ErasureRollbackTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');

        $this->extend((new UserData())->addType(ThrowingType::class));

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'user5', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user5@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => 4],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Their discussion', 'user_id' => 5, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'participant_count' => 1, 'created_at' => Carbon::now()],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>', 'created_at' => Carbon::now()],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 5, 'verification_token' => 'abc123', 'status' => 'user_confirmed', 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now()],
            ],
        ]);
    }

    protected function process(): \Psr\Http\Message\ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/user-erasure-requests/1', [
                'authenticatedAs' => 3,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'processorComment' => 'Processed',
                            'processedMode' => ErasureRequest::MODE_DELETION,
                        ],
                    ],
                ],
            ])
        );
    }

    #[Test]
    public function a_failing_data_type_rolls_back_the_erasure_and_leaves_the_request_open()
    {
        $response = $this->process();

        $this->assertEquals(500, $response->getStatusCode());

        // Nothing the earlier data types did survives.
        $this->assertNotNull(User::find(5));
        $this->assertNotNull(Post::find(1));
        $this->assertNotNull(Discussion::find(1));

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertNull($request->processed_at);
    }

    #[Test]
    public function a_failed_request_can_be_processed_again()
    {
        $this->assertEquals(500, $this->process()->getStatusCode());

        DataProcessor::removeType(ThrowingType::class);

        $response = $this->process();

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $this->assertNull(User::find(5));

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertNotNull($request->processed_at);
    }
}

class ThrowingType extends Type
{
    public static function dataType(): string
    {
        return 'throwing';
    }

    public static function exportDescription(): string
    {
        return '';
    }

    public function export(): ?array
    {
        return null;
    }

    public static function anonymizeDescription(): string
    {
        return '';
    }

    public function anonymize(): void
    {
        throw new RuntimeException('This data type always fails.');
    }

    public static function deleteDescription(): string
    {
        return '';
    }

    public function delete(): void
    {
        throw new RuntimeException('This data type always fails.');
    }
}
