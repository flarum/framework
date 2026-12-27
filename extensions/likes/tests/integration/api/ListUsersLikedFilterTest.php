<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Likes\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ListUsersLikedFilterTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int ADMIN = 1;
    private const int MEMBER = 2;
    private const int MODERATOR = 3;
    private const int AUTHOR = 4;

    private const int VISIBLE_POST = 1;
    private const int RESTRICTED_TAG_POST = 2;
    private const int HIDDEN_POST = 3;
    private const int UNAPPROVED_POST = 4;
    private const int UNKNOWN_POST = 999;
    private const string OUT_OF_RANGE_POST = '99999999999999999999';

    private const int VISIBLE_POST_LIKER = 5;
    private const int RESTRICTED_TAG_POST_LIKER = 6;
    private const int HIDDEN_POST_LIKER = 7;
    private const int UNAPPROVED_POST_LIKER = 8;

    private const array ALL_USERS = [
        self::ADMIN,
        self::MEMBER,
        self::MODERATOR,
        self::AUTHOR,
        self::VISIBLE_POST_LIKER,
        self::RESTRICTED_TAG_POST_LIKER,
        self::HIDDEN_POST_LIKER,
        self::UNAPPROVED_POST_LIKER,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-approval', 'flarum-likes');

        $postRow = fn (int $id, int $discussionId, int $number, int $userId, array $attributes = []): array => $attributes + [
            'id' => $id,
            'discussion_id' => $discussionId,
            'number' => $number,
            'user_id' => $userId,
            'created_at' => Carbon::now(),
            'type' => 'comment',
            'content' => '<t><p>Post</p></t>',
            'is_private' => 0,
            'is_approved' => 1,
        ];

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'Restricted', 'slug' => 'restricted', 'position' => 0, 'is_restricted' => true],
                ['id' => 2, 'name' => 'Open', 'slug' => 'open', 'position' => 1, 'is_restricted' => false],
            ],
            User::class => [
                $this->normalUser(),
                ['id' => self::MODERATOR, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::AUTHOR, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::VISIBLE_POST_LIKER, 'username' => 'visible_post_liker', 'email' => 'visible_post_liker@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::RESTRICTED_TAG_POST_LIKER, 'username' => 'restricted_tag_post_liker', 'email' => 'restricted_tag_post_liker@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::HIDDEN_POST_LIKER, 'username' => 'hidden_post_liker', 'email' => 'hidden_post_liker@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::UNAPPROVED_POST_LIKER, 'username' => 'unapproved_post_liker', 'email' => 'unapproved_post_liker@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Open', 'user_id' => 1, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'first_post_id' => 1, 'comment_count' => 3, 'last_post_number' => 3],
                ['id' => 2, 'title' => 'Restricted', 'user_id' => 1, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'first_post_id' => 2, 'comment_count' => 1, 'last_post_number' => 1],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 2],
                ['discussion_id' => 2, 'tag_id' => 1],
            ],
            Post::class => [
                $postRow(self::VISIBLE_POST, 1, 1, 1),
                $postRow(self::RESTRICTED_TAG_POST, 2, 1, 1),
                $postRow(self::HIDDEN_POST, 1, 2, self::AUTHOR, ['hidden_at' => Carbon::now(), 'hidden_user_id' => 1]),
                $postRow(self::UNAPPROVED_POST, 1, 3, self::AUTHOR, ['is_private' => 1, 'is_approved' => 0]),
            ],
            'post_likes' => [
                ['post_id' => self::VISIBLE_POST, 'user_id' => self::VISIBLE_POST_LIKER],
                ['post_id' => self::RESTRICTED_TAG_POST, 'user_id' => self::RESTRICTED_TAG_POST_LIKER],
                ['post_id' => self::HIDDEN_POST, 'user_id' => self::HIDDEN_POST_LIKER],
                ['post_id' => self::UNAPPROVED_POST, 'user_id' => self::UNAPPROVED_POST_LIKER],
            ],
            Group::class => [
                ['id' => 5, 'name_singular' => 'Tag moderator', 'name_plural' => 'Tag moderators', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => self::MODERATOR, 'group_id' => 5],
            ],
            'group_permission' => [
                ['group_id' => Group::GUEST_ID, 'permission' => 'searchUsers'],
                ['group_id' => 5, 'permission' => 'tag1.viewForum'],
                ['group_id' => 5, 'permission' => 'discussion.hidePosts'],
                ['group_id' => 5, 'permission' => 'discussion.approvePosts'],
            ],
        ]);
    }

    #[Test]
    #[DataProvider('likedFilterProvider')]
    public function liked_filter_only_matches_posts_the_actor_can_see(?int $authenticatedAs, string $postId, bool $negate, array $expectedUserIds): void
    {
        $response = $this->send(
            $this->request('GET', '/api/users', $authenticatedAs !== null ? ['authenticatedAs' => $authenticatedAs] : [])
                ->withQueryParams(['filter' => [($negate ? '-' : '').'liked' => $postId]])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $userIds = array_map(intval(...), array_column(json_decode((string) $response->getBody(), true)['data'], 'id'));
        sort($userIds);

        $this->assertEquals($expectedUserIds, $userIds);
    }

    /**
     * The moderator sees the restricted tag through `tag1.viewForum`, hidden posts through
     * `discussion.hidePosts` and unapproved posts through `discussion.approvePosts`.
     */
    public static function likedFilterProvider(): array
    {
        $allBut = fn (int $userId): array => array_values(array_diff(self::ALL_USERS, [$userId]));

        $rows = [
            'member filtering by a visible post finds its liker' => ['authenticatedAs' => self::MEMBER, 'postId' => self::VISIBLE_POST, 'negate' => false, 'expectedUserIds' => [self::VISIBLE_POST_LIKER]],
            'member excluding a visible post leaves out its liker' => ['authenticatedAs' => self::MEMBER, 'postId' => self::VISIBLE_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::VISIBLE_POST_LIKER)],
            'member filtering by a post in a restricted tag finds no users' => ['authenticatedAs' => self::MEMBER, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => false, 'expectedUserIds' => []],
            'member excluding a post in a restricted tag keeps every user' => ['authenticatedAs' => self::MEMBER, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'member filtering by a hidden post finds no users' => ['authenticatedAs' => self::MEMBER, 'postId' => self::HIDDEN_POST, 'negate' => false, 'expectedUserIds' => []],
            'member excluding a hidden post keeps every user' => ['authenticatedAs' => self::MEMBER, 'postId' => self::HIDDEN_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'member filtering by an unapproved post finds no users' => ['authenticatedAs' => self::MEMBER, 'postId' => self::UNAPPROVED_POST, 'negate' => false, 'expectedUserIds' => []],
            'member excluding an unapproved post keeps every user' => ['authenticatedAs' => self::MEMBER, 'postId' => self::UNAPPROVED_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'member filtering by an unknown post id finds no users' => ['authenticatedAs' => self::MEMBER, 'postId' => self::UNKNOWN_POST, 'negate' => false, 'expectedUserIds' => []],
            'member excluding an unknown post id keeps every user' => ['authenticatedAs' => self::MEMBER, 'postId' => self::UNKNOWN_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'member filtering by an out-of-range post id finds no users' => ['authenticatedAs' => self::MEMBER, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => false, 'expectedUserIds' => []],
            'member excluding an out-of-range post id keeps every user' => ['authenticatedAs' => self::MEMBER, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'admin filtering by a visible post finds its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::VISIBLE_POST, 'negate' => false, 'expectedUserIds' => [self::VISIBLE_POST_LIKER]],
            'admin excluding a visible post leaves out its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::VISIBLE_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::VISIBLE_POST_LIKER)],
            'admin filtering by a post in a restricted tag finds its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => false, 'expectedUserIds' => [self::RESTRICTED_TAG_POST_LIKER]],
            'admin excluding a post in a restricted tag leaves out its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::RESTRICTED_TAG_POST_LIKER)],
            'admin filtering by a hidden post finds its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::HIDDEN_POST, 'negate' => false, 'expectedUserIds' => [self::HIDDEN_POST_LIKER]],
            'admin excluding a hidden post leaves out its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::HIDDEN_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::HIDDEN_POST_LIKER)],
            'admin filtering by an unapproved post finds its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::UNAPPROVED_POST, 'negate' => false, 'expectedUserIds' => [self::UNAPPROVED_POST_LIKER]],
            'admin excluding an unapproved post leaves out its liker' => ['authenticatedAs' => self::ADMIN, 'postId' => self::UNAPPROVED_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::UNAPPROVED_POST_LIKER)],
            'admin filtering by an unknown post id finds no users' => ['authenticatedAs' => self::ADMIN, 'postId' => self::UNKNOWN_POST, 'negate' => false, 'expectedUserIds' => []],
            'admin excluding an unknown post id keeps every user' => ['authenticatedAs' => self::ADMIN, 'postId' => self::UNKNOWN_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'admin filtering by an out-of-range post id finds no users' => ['authenticatedAs' => self::ADMIN, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => false, 'expectedUserIds' => []],
            'admin excluding an out-of-range post id keeps every user' => ['authenticatedAs' => self::ADMIN, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'moderator filtering by a visible post finds its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::VISIBLE_POST, 'negate' => false, 'expectedUserIds' => [self::VISIBLE_POST_LIKER]],
            'moderator excluding a visible post leaves out its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::VISIBLE_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::VISIBLE_POST_LIKER)],
            'moderator filtering by a post in a restricted tag finds its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => false, 'expectedUserIds' => [self::RESTRICTED_TAG_POST_LIKER]],
            'moderator excluding a post in a restricted tag leaves out its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::RESTRICTED_TAG_POST_LIKER)],
            'moderator filtering by a hidden post finds its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::HIDDEN_POST, 'negate' => false, 'expectedUserIds' => [self::HIDDEN_POST_LIKER]],
            'moderator excluding a hidden post leaves out its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::HIDDEN_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::HIDDEN_POST_LIKER)],
            'moderator filtering by an unapproved post finds its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::UNAPPROVED_POST, 'negate' => false, 'expectedUserIds' => [self::UNAPPROVED_POST_LIKER]],
            'moderator excluding an unapproved post leaves out its liker' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::UNAPPROVED_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::UNAPPROVED_POST_LIKER)],
            'moderator filtering by an unknown post id finds no users' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::UNKNOWN_POST, 'negate' => false, 'expectedUserIds' => []],
            'moderator excluding an unknown post id keeps every user' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::UNKNOWN_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'moderator filtering by an out-of-range post id finds no users' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => false, 'expectedUserIds' => []],
            'moderator excluding an out-of-range post id keeps every user' => ['authenticatedAs' => self::MODERATOR, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'author filtering by a visible post finds its liker' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::VISIBLE_POST, 'negate' => false, 'expectedUserIds' => [self::VISIBLE_POST_LIKER]],
            'author excluding a visible post leaves out its liker' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::VISIBLE_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::VISIBLE_POST_LIKER)],
            'author filtering by a post in a restricted tag finds no users' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => false, 'expectedUserIds' => []],
            'author excluding a post in a restricted tag keeps every user' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'author filtering by their hidden post finds its liker' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::HIDDEN_POST, 'negate' => false, 'expectedUserIds' => [self::HIDDEN_POST_LIKER]],
            'author excluding their hidden post leaves out its liker' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::HIDDEN_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::HIDDEN_POST_LIKER)],
            'author filtering by their unapproved post finds its liker' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::UNAPPROVED_POST, 'negate' => false, 'expectedUserIds' => [self::UNAPPROVED_POST_LIKER]],
            'author excluding their unapproved post leaves out its liker' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::UNAPPROVED_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::UNAPPROVED_POST_LIKER)],
            'author filtering by an unknown post id finds no users' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::UNKNOWN_POST, 'negate' => false, 'expectedUserIds' => []],
            'author excluding an unknown post id keeps every user' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::UNKNOWN_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'author filtering by an out-of-range post id finds no users' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => false, 'expectedUserIds' => []],
            'author excluding an out-of-range post id keeps every user' => ['authenticatedAs' => self::AUTHOR, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'guest filtering by a visible post finds its liker' => ['authenticatedAs' => null, 'postId' => self::VISIBLE_POST, 'negate' => false, 'expectedUserIds' => [self::VISIBLE_POST_LIKER]],
            'guest excluding a visible post leaves out its liker' => ['authenticatedAs' => null, 'postId' => self::VISIBLE_POST, 'negate' => true, 'expectedUserIds' => $allBut(self::VISIBLE_POST_LIKER)],
            'guest filtering by a post in a restricted tag finds no users' => ['authenticatedAs' => null, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => false, 'expectedUserIds' => []],
            'guest excluding a post in a restricted tag keeps every user' => ['authenticatedAs' => null, 'postId' => self::RESTRICTED_TAG_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'guest filtering by a hidden post finds no users' => ['authenticatedAs' => null, 'postId' => self::HIDDEN_POST, 'negate' => false, 'expectedUserIds' => []],
            'guest excluding a hidden post keeps every user' => ['authenticatedAs' => null, 'postId' => self::HIDDEN_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'guest filtering by an unapproved post finds no users' => ['authenticatedAs' => null, 'postId' => self::UNAPPROVED_POST, 'negate' => false, 'expectedUserIds' => []],
            'guest excluding an unapproved post keeps every user' => ['authenticatedAs' => null, 'postId' => self::UNAPPROVED_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'guest filtering by an unknown post id finds no users' => ['authenticatedAs' => null, 'postId' => self::UNKNOWN_POST, 'negate' => false, 'expectedUserIds' => []],
            'guest excluding an unknown post id keeps every user' => ['authenticatedAs' => null, 'postId' => self::UNKNOWN_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
            'guest filtering by an out-of-range post id finds no users' => ['authenticatedAs' => null, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => false, 'expectedUserIds' => []],
            'guest excluding an out-of-range post id keeps every user' => ['authenticatedAs' => null, 'postId' => self::OUT_OF_RANGE_POST, 'negate' => true, 'expectedUserIds' => self::ALL_USERS],
        ];

        return array_map(fn (array $row): array => array_replace($row, ['postId' => (string) $row['postId']]), $rows);
    }

    #[Test]
    #[DataProvider('malformedLikedFilterProvider')]
    public function malformed_liked_filter_is_rejected(string|array $liked): void
    {
        $response = $this->send(
            $this->request('GET', '/api/users', ['authenticatedAs' => self::MEMBER])
                ->withQueryParams(['filter' => ['liked' => $liked]])
        );

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
    }

    public static function malformedLikedFilterProvider(): array
    {
        return [
            'a non-numeric post id' => ['liked' => 'abc'],
            'a comma-separated list of post ids' => ['liked' => '1,2'],
            'an array of post ids' => ['liked' => ['1']],
        ];
    }
}
