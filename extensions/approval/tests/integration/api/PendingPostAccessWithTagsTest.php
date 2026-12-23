<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Approval\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class PendingPostAccessWithTagsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-flags', 'flarum-approval');

        $discussion = fn (int $id): array => ['id' => $id, 'title' => "Discussion $id", 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => $id, 'last_post_id' => $id, 'last_post_number' => 1, 'comment_count' => 1];
        $firstPost = fn (int $id): array => ['id' => $id, 'discussion_id' => $id, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Approved</p></t>', 'number' => 1];
        $pendingReply = fn (int $discussionId): array => ['id' => static::replyId($discussionId), 'discussion_id' => $discussionId, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Pending</p></t>', 'number' => 2, 'is_approved' => 0, 'is_private' => 1];

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'Approvable', 'slug' => 'approvable', 'position' => 0, 'is_restricted' => true],
                ['id' => 2, 'name' => 'Flags only', 'slug' => 'flags-only', 'position' => 1, 'is_restricted' => true],
                ['id' => 3, 'name' => 'Open', 'slug' => 'open', 'position' => 2, 'is_restricted' => false],
                ['id' => 4, 'name' => 'Open child', 'slug' => 'open-child', 'position' => 0, 'parent_id' => 2, 'is_restricted' => false],
            ],
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'tagapprover', 'email' => 'tagapprover@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'approver', 'email' => 'approver@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'member', 'email' => 'member@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'approverwithoutparent', 'email' => 'approverwithoutparent@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => array_map($discussion, range(1, 6)),
            Post::class => [...array_map($firstPost, range(1, 6)), ...array_map($pendingReply, range(1, 6))],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 2],
                ['discussion_id' => 3, 'tag_id' => 3],
                ['discussion_id' => 5, 'tag_id' => 4],
                ['discussion_id' => 6, 'tag_id' => 1],
                ['discussion_id' => 6, 'tag_id' => 2],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Tag approver', 'name_plural' => 'Tag approvers', 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'Approver', 'name_plural' => 'Approvers', 'is_hidden' => 0],
                ['id' => 12, 'name_singular' => 'Approver without parent view', 'name_plural' => 'Approvers without parent view', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 10],
                ['user_id' => 4, 'group_id' => 11],
                ['user_id' => 6, 'group_id' => 12],
            ],
            'group_permission' => [
                ['group_id' => 10, 'permission' => 'tag1.viewForum'],
                ['group_id' => 10, 'permission' => 'tag1.discussion.approvePosts'],
                ['group_id' => 10, 'permission' => 'tag2.viewForum'],
                ['group_id' => 11, 'permission' => 'tag1.viewForum'],
                ['group_id' => 11, 'permission' => 'tag1.discussion.approvePosts'],
                ['group_id' => 11, 'permission' => 'tag2.viewForum'],
                ['group_id' => 11, 'permission' => 'discussion.approvePosts'],
                ['group_id' => 12, 'permission' => 'discussion.approvePosts'],
            ],
        ]);

        // Selects the LIKE search: MySQL's fulltext index only sees committed rows, not this test's transaction.
        $this->setting('search_cjk_mode', '1');
    }

    protected static function replyId(int $discussionId): int
    {
        return 10 + $discussionId;
    }

    public static function visibility(): array
    {
        return [
            'tag approver, tag where they may approve' => [3, 1, true],
            'tag approver, tag where they may not approve' => [3, 2, false],
            'tag approver, unrestricted tag' => [3, 3, false],
            'global approver, unrestricted tag' => [4, 3, true],
            'global approver, no tags' => [4, 4, true],
            'global approver, restricted tag that grants approval' => [4, 1, true],
            'global approver, restricted tag that does not grant approval' => [4, 2, false],
            'global approver, unrestricted child of a restricted tag that does not grant approval' => [4, 5, true],
            'global approver who may not view the parent, unrestricted child of a restricted tag' => [6, 5, false],
            'global approver, two restricted tags, one does not grant approval' => [4, 6, false],
            'member' => [5, 3, false],
            'author' => [2, 3, true],
            'admin' => [1, 2, true],
        ];
    }

    #[Test]
    #[DataProvider('visibility')]
    public function pending_reply_is_visible_only_where_the_user_may_approve(int $actorId, int $discussionId, bool $canSee)
    {
        $response = $this->send(
            $this->request('GET', '/api/posts/'.static::replyId($discussionId), ['authenticatedAs' => $actorId])
        );

        $this->assertEquals($canSee ? 200 : 404, $response->getStatusCode(), $response->getBody()->getContents());
    }

    #[Test]
    #[DataProvider('visibility')]
    public function pending_reply_is_listed_only_where_the_user_may_approve(int $actorId, int $discussionId, bool $canSee)
    {
        $this->assertListedPosts($canSee, $discussionId, $this->request('GET', '/api/posts', ['authenticatedAs' => $actorId])
            ->withQueryParams(['filter' => ['discussion' => $discussionId]]));
    }

    #[Test]
    #[DataProvider('visibility')]
    public function pending_reply_is_found_by_search_only_where_the_user_may_approve(int $actorId, int $discussionId, bool $canSee)
    {
        $this->assertListedPosts($canSee, $discussionId, $this->request('GET', '/api/posts', ['authenticatedAs' => $actorId])
            ->withQueryParams(['filter' => ['q' => 'Pending']]));
    }

    protected function assertListedPosts(bool $canSee, int $discussionId, ServerRequestInterface $request): void
    {
        $response = $this->send($request);

        $this->assertEquals(200, $response->getStatusCode());

        $ids = Arr::pluck(json_decode($response->getBody()->getContents(), true)['data'], 'id');

        $replyId = (string) static::replyId($discussionId);

        if ($canSee) {
            $this->assertContains($replyId, $ids);
        } else {
            $this->assertNotContains($replyId, $ids);
        }
    }
}
