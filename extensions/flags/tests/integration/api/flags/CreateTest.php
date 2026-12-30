<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Flags\Tests\integration\api\flags;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Flags\Flag;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class CreateTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Flag me', 'created_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 2],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'number' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => Carbon::now()],
                ['id' => 2, 'discussion_id' => 1, 'user_id' => 2, 'number' => 2, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => Carbon::now()],
            ],
        ]);
    }

    public static function dataWithoutAPost(): array
    {
        return [
            'null post' => [['relationships' => ['post' => ['data' => null]]]],
            'no post relationship' => [['relationships' => []]],
            'no relationships' => [[]],
        ];
    }

    #[Test]
    #[DataProvider('dataWithoutAPost')]
    public function a_flag_without_a_post_is_a_validation_error(array $data): void
    {
        $response = $this->send($this->request('POST', '/api/flags', [
            'authenticatedAs' => 2,
            'json' => ['data' => [
                'type' => 'flags',
                'attributes' => ['reason' => 'spam'],
            ] + $data],
        ]));

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(422, $response->getStatusCode(), json_encode($body));
        $this->assertEquals(['/data/relationships/post'], array_column(array_column($body['errors'], 'source'), 'pointer'));
        $this->assertEquals(0, Flag::query()->count());
    }

    #[Test]
    public function a_flag_for_another_reason_without_details_points_at_the_details_first(): void
    {
        $response = $this->send($this->request('POST', '/api/flags', [
            'authenticatedAs' => 2,
            'json' => ['data' => [
                'type' => 'flags',
                'attributes' => ['reason' => null, 'reasonDetail' => ''],
                'relationships' => ['post' => ['data' => ['type' => 'posts', 'id' => '1']]],
            ]],
        ]));

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(422, $response->getStatusCode(), json_encode($body));
        $this->assertEquals('/data/attributes/reasonDetail', $body['errors'][0]['source']['pointer']);
    }

    #[Test]
    #[DataProvider('malformedPostData')]
    public function a_post_that_is_not_an_identifier_object_is_rejected(mixed $data): void
    {
        $response = $this->flagPost($data);

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(400, $response->getStatusCode(), json_encode($body));
        $this->assertEquals('/data/relationships/post/data', $body['errors'][0]['source']['pointer']);
    }

    public static function malformedPostData(): array
    {
        return [
            'string' => ['x'],
            'integer' => [1],
            'true' => [true],
            'false' => [false],
            'empty list' => [[]],
        ];
    }

    #[Test]
    #[DataProvider('acceptedPostData')]
    public function a_post_identifier_is_accepted(array $data): void
    {
        $response = $this->flagPost($data);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(1, Flag::query()->where('post_id', 2)->where('user_id', 1)->count());
    }

    public static function acceptedPostData(): array
    {
        return [
            'string id' => [['type' => 'posts', 'id' => '2']],
            'integer id' => [['type' => 'posts', 'id' => 2]],
            'no type' => [['id' => '2']],
        ];
    }

    #[Test]
    public function a_dotted_key_does_not_stand_in_for_the_post(): void
    {
        $this->prepareDatabase([
            Post::class => [
                ['id' => 3, 'discussion_id' => 1, 'user_id' => 1, 'number' => 3, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => Carbon::now()],
            ],
            Flag::class => [
                ['id' => 1, 'post_id' => 1, 'user_id' => 2, 'type' => 'user', 'reason' => 'spam', 'created_at' => Carbon::now()],
                ['id' => 2, 'post_id' => 3, 'user_id' => 2, 'type' => 'user', 'reason' => 'spam', 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send($this->request('POST', '/api/flags', [
            'authenticatedAs' => 2,
            'json' => [
                'data.relationships.post.data.id' => '3',
                'data' => [
                    'type' => 'flags',
                    'attributes' => ['reason' => 'offensive'],
                    'relationships' => ['post' => ['data' => ['type' => 'posts', 'id' => '1']]],
                ],
            ],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals([1 => 1, 2 => 3], Flag::query()->orderBy('id')->pluck('post_id', 'id')->all());
        $this->assertEquals('offensive', Flag::query()->findOrFail(1)->reason);
    }

    private function flagPost(mixed $data): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/flags', [
            'authenticatedAs' => 1,
            'json' => ['data' => [
                'type' => 'flags',
                'attributes' => ['reason' => 'spam'],
                'relationships' => ['post' => ['data' => $data]],
            ]],
        ]));
    }
}
