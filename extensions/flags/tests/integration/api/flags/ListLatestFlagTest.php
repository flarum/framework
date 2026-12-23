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
use Flarum\Extend;
use Flarum\Flags\Flag;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;

class ListLatestFlagTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags');

        $now = Carbon::now();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'normal3', 'email' => 'normal3@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['group_id' => Group::MODERATOR_ID, 'user_id' => 3],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'discussion.viewFlags'],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => '', 'user_id' => 1, 'comment_count' => 3],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p></p></t>'],
                ['id' => 2, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p></p></t>'],
                ['id' => 3, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p></p></t>'],
            ],
            // Newest-first by latest flag (posts 2, 1, 3) differs from post ID order.
            Flag::class => [
                ['id' => 1, 'post_id' => 3, 'user_id' => 2, 'reason' => 'off_topic', 'created_at' => $now->copy()->addMinutes(1)],
                ['id' => 2, 'post_id' => 2, 'user_id' => 2, 'reason' => 'spam', 'created_at' => $now->copy()->addMinutes(2)],
                ['id' => 3, 'post_id' => 2, 'user_id' => 4, 'reason' => 'inappropriate', 'created_at' => $now->copy()->addMinutes(3)],
                ['id' => 4, 'post_id' => 1, 'user_id' => 2, 'reason' => 'other', 'created_at' => $now->copy()->addMinutes(4)],
                ['id' => 5, 'post_id' => 2, 'user_id' => 3, 'reason' => 'off_topic', 'created_at' => $now->copy()->addMinutes(5)],
            ],
        ]);
    }

    protected function list(int $actorId, array $query = []): array
    {
        $response = $this->send(
            $this->request('GET', '/api/flags', ['authenticatedAs' => $actorId])->withQueryParams($query)
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }

    #[Test]
    public function lists_the_latest_flag_of_each_post_newest_first()
    {
        foreach ([1, 3] as $actorId) {
            $data = $this->list($actorId)['data'];

            $this->assertSame(['5', '4', '1'], Arr::pluck($data, 'id'), "actor $actorId");
            $this->assertSame(['2', '1', '3'], Arr::pluck($data, 'relationships.post.data.id'), "actor $actorId");
            $this->assertSame(['3', '2', '2'], Arr::pluck($data, 'relationships.user.data.id'), "actor $actorId");
            $this->assertSame(['off_topic', 'other', 'off_topic'], Arr::pluck($data, 'attributes.reason'), "actor $actorId");
        }
    }

    #[Test]
    public function pages_follow_the_newest_first_order()
    {
        $first = $this->list(1, ['page' => ['limit' => 2]]);
        $second = $this->list(1, ['page' => ['limit' => 2, 'offset' => 2]]);

        $this->assertSame(['5', '4'], Arr::pluck($first['data'], 'id'));
        $this->assertSame(['1'], Arr::pluck($second['data'], 'id'));
        $this->assertSame(3, $first['meta']['page']['total'] ?? null);
    }

    #[Test]
    public function an_older_flag_stands_in_when_the_latest_is_not_visible()
    {
        $this->extend(
            (new Extend\ModelVisibility(Flag::class))
                ->scope(function (User $actor, Builder $query): void {
                    $query->where('flags.user_id', '!=', 3);
                })
        );

        $data = $this->list(1)['data'];

        $this->assertSame(['4', '3', '1'], Arr::pluck($data, 'id'));
        $this->assertSame(['1', '2', '3'], Arr::pluck($data, 'relationships.post.data.id'));
    }

    #[Test]
    public function a_visibility_scope_that_joins_and_selects_still_lists_flags()
    {
        $this->extend(
            (new Extend\ModelVisibility(Flag::class))
                ->scope(function (User $actor, Builder $query): void {
                    $query->select('flags.*')
                        ->join('posts as flagged_posts', 'flagged_posts.id', '=', 'flags.post_id')
                        ->where('flagged_posts.id', '>', 0);
                })
        );

        $this->assertSame(['5', '4', '1'], Arr::pluck($this->list(1)['data'], 'id'));
    }
}
