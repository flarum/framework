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
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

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
                ['id' => 1, 'title' => 'Flag me', 'created_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'number' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => Carbon::now()],
            ],
        ]);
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
}
