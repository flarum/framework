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
use Flarum\Extend;
use Flarum\Flags\Flag;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @see https://github.com/flarum/framework/issues/3594
 */
class PendingDiscussionAccessWithTagsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-flags', 'flarum-approval');

        // Stands in for another extension that makes discussion 7 private, so only the empty-discussion check decides.
        $this->extend((new Extend\ModelVisibility(Discussion::class))
            ->scope(fn (User $actor, $query) => $query->orWhere('discussions.id', 7), 'viewPrivate'));

        $pending = fn (int $id): array => ['id' => $id, 'title' => "Pending $id", 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => $id, 'last_post_id' => $id, 'last_post_number' => 1, 'comment_count' => 0, 'is_approved' => 0, 'is_private' => 1];
        $pendingPost = fn (int $id): array => ['id' => $id, 'discussion_id' => $id, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Pending</p></t>', 'number' => 1, 'is_approved' => 0, 'is_private' => 1];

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
                ['id' => 6, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 7, 'username' => 'approverwithoutparent', 'email' => 'approverwithoutparent@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [$pending(1), $pending(2), $pending(3), $pending(4), $pending(5), $pending(6), $pending(7)],
            Post::class => [$pendingPost(1), $pendingPost(2), $pendingPost(3), $pendingPost(4), $pendingPost(5), $pendingPost(6), $pendingPost(7)],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 2],
                ['discussion_id' => 3, 'tag_id' => 3],
                ['discussion_id' => 5, 'tag_id' => 4],
                ['discussion_id' => 6, 'tag_id' => 1],
                ['discussion_id' => 6, 'tag_id' => 2],
                ['discussion_id' => 7, 'tag_id' => 2],
            ],
            Flag::class => [
                ['id' => 1, 'post_id' => 1, 'type' => 'approval', 'user_id' => null, 'created_at' => Carbon::now()],
                ['id' => 2, 'post_id' => 2, 'type' => 'approval', 'user_id' => null, 'created_at' => Carbon::now()],
                ['id' => 3, 'post_id' => 3, 'type' => 'approval', 'user_id' => null, 'created_at' => Carbon::now()],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Tag approver', 'name_plural' => 'Tag approvers', 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'Approver', 'name_plural' => 'Approvers', 'is_hidden' => 0],
                ['id' => 12, 'name_singular' => 'Moderator', 'name_plural' => 'Moderators', 'is_hidden' => 0],
                ['id' => 13, 'name_singular' => 'Approver without parent view', 'name_plural' => 'Approvers without parent view', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 10],
                ['user_id' => 4, 'group_id' => 11],
                ['user_id' => 6, 'group_id' => 12],
                ['user_id' => 7, 'group_id' => 13],
            ],
            'group_permission' => [
                ['group_id' => 10, 'permission' => 'tag1.viewForum'],
                ['group_id' => 10, 'permission' => 'tag1.discussion.viewFlags'],
                ['group_id' => 10, 'permission' => 'tag1.discussion.approvePosts'],
                ['group_id' => 10, 'permission' => 'tag2.viewForum'],
                ['group_id' => 10, 'permission' => 'tag2.discussion.viewFlags'],
                ['group_id' => 11, 'permission' => 'tag1.viewForum'],
                ['group_id' => 11, 'permission' => 'tag1.discussion.approvePosts'],
                ['group_id' => 11, 'permission' => 'tag2.viewForum'],
                ['group_id' => 11, 'permission' => 'discussion.viewFlags'],
                ['group_id' => 11, 'permission' => 'discussion.approvePosts'],
                ['group_id' => 12, 'permission' => 'tag2.viewForum'],
                ['group_id' => 12, 'permission' => 'discussion.approvePosts'],
                ['group_id' => 12, 'permission' => 'discussion.editPosts'],
                ['group_id' => 13, 'permission' => 'discussion.approvePosts'],
            ],
        ]);

        // Selects the LIKE search: MySQL's fulltext index only sees committed rows, not this test's transaction.
        $this->setting('search_cjk_mode', '1');
    }

    public static function visibility(): array
    {
        return [
            'tag approver, tag where they may approve' => [3, 1, true],
            'tag approver, tag where they may only view flags' => [3, 2, false],
            'tag approver, unrestricted tag' => [3, 3, false],
            'global approver, unrestricted tag' => [4, 3, true],
            'global approver, no tags' => [4, 4, true],
            'global approver, restricted tag that grants approval' => [4, 1, true],
            'global approver, restricted tag that does not grant approval' => [4, 2, false],
            'global approver, unrestricted child of a restricted tag that does not grant approval' => [4, 5, true],
            'global approver who may not view the parent, unrestricted child of a restricted tag' => [7, 5, false],
            'global approver, two restricted tags, one does not grant approval' => [4, 6, false],
            'global approver, private for another reason, restricted tag that does not grant approval' => [4, 7, false],
            'global approver who may edit posts, unrestricted tag' => [6, 3, true],
            'global approver who may edit posts, restricted tag that does not grant approval' => [6, 2, false],
            'member' => [5, 3, false],
            'author' => [2, 3, true],
            'admin' => [1, 2, true],
        ];
    }

    #[Test]
    #[DataProvider('visibility')]
    public function pending_discussion_is_visible_only_where_the_user_may_approve(int $actorId, int $discussionId, bool $canSee)
    {
        $response = $this->send(
            $this->request('GET', "/api/discussions/$discussionId", ['authenticatedAs' => $actorId])
        );

        $this->assertEquals($canSee ? 200 : 404, $response->getStatusCode(), $response->getBody()->getContents());

        $response = $this->send(
            $this->request('GET', "/api/posts/$discussionId", ['authenticatedAs' => $actorId])
        );

        $this->assertEquals($canSee ? 200 : 404, $response->getStatusCode(), $response->getBody()->getContents());
    }

    #[Test]
    #[DataProvider('visibility')]
    public function pending_discussion_is_listed_only_where_the_user_may_approve(int $actorId, int $discussionId, bool $canSee)
    {
        $this->assertListedDiscussions($canSee, $discussionId, $this->request('GET', '/api/discussions', ['authenticatedAs' => $actorId]));
    }

    #[Test]
    #[DataProvider('visibility')]
    public function pending_discussion_is_found_by_search_only_where_the_user_may_approve(int $actorId, int $discussionId, bool $canSee)
    {
        $this->assertListedDiscussions($canSee, $discussionId, $this->request('GET', '/api/discussions', ['authenticatedAs' => $actorId])
            ->withQueryParams(['filter' => ['q' => 'Pending']]));
    }

    #[Test]
    public function tag_approver_can_approve_only_in_the_tag_where_they_may_approve()
    {
        $approve = fn (int $postId): ResponseInterface => $this->send(
            $this->request('PATCH', "/api/posts/$postId", [
                'authenticatedAs' => 3,
                'json' => ['data' => ['attributes' => ['isApproved' => true]]],
            ])
        );

        $response = $approve(1);
        $this->assertEquals(200, $response->getStatusCode(), $response->getBody()->getContents());
        $this->assertEquals(1, $this->database()->table('discussions')->where('id', 1)->value('is_approved'));

        $this->assertEquals(404, $approve(2)->getStatusCode());
        $this->assertEquals(0, $this->database()->table('discussions')->where('id', 2)->value('is_approved'));
    }

    #[Test]
    public function tag_approver_sees_approval_flags_only_for_discussions_they_can_see()
    {
        $response = $this->send(
            $this->request('GET', '/api/flags', ['authenticatedAs' => 3])
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEqualsCanonicalizing(['1'], Arr::pluck(json_decode($response->getBody()->getContents(), true)['data'], 'id'));
    }

    protected function assertListedDiscussions(bool $canSee, int $discussionId, ServerRequestInterface $request): void
    {
        $response = $this->send($request);

        $this->assertEquals(200, $response->getStatusCode());

        $ids = Arr::pluck(json_decode($response->getBody()->getContents(), true)['data'], 'id');

        if ($canSee) {
            $this->assertContains((string) $discussionId, $ids);
        } else {
            $this->assertNotContains((string) $discussionId, $ids);
        }
    }
}
