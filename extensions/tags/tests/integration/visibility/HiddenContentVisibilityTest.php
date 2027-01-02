<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\visibility;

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

/**
 * Hidden and empty content is visible where the tags DiscussionPolicy grants
 * `hide`, `hidePosts` and `editPosts`: a restricted tag must grant them itself,
 * whatever the actor holds globally.
 */
class HiddenContentVisibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int ADMIN = 1;
    private const int MEMBER = 2;
    private const int GLOBAL_MODERATOR = 3;
    private const int TAG_MODERATOR = 4;
    private const int AUTHOR = 5;

    /**
     * Offsets of the discussion (and post) IDs, by where the discussion is.
     */
    private const int UNTAGGED = 1;
    private const int OPEN = 2;
    private const int NOT_GRANTED = 3;
    private const int GRANTED = 4;

    private const int HIDDEN = 10;
    private const int EMPTY = 20;
    private const int WITH_HIDDEN_POST = 30;
    private const int HIDDEN_POST = 40;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $now = Carbon::now();
        $discussions = $posts = $discussionTag = [];

        foreach ([self::UNTAGGED => null, self::OPEN => 1, self::NOT_GRANTED => 2, self::GRANTED => 3] as $place => $tag) {
            $hidden = self::HIDDEN + $place;
            $empty = self::EMPTY + $place;
            $withHiddenPost = self::WITH_HIDDEN_POST + $place;
            $hiddenPost = self::HIDDEN_POST + $place;

            $discussions[] = ['id' => $hidden, 'title' => 'Hidden', 'user_id' => self::AUTHOR, 'first_post_id' => $hidden, 'comment_count' => 1, 'created_at' => $now, 'hidden_at' => $now, 'hidden_user_id' => self::ADMIN];
            $discussions[] = ['id' => $empty, 'title' => 'Empty', 'user_id' => self::AUTHOR, 'comment_count' => 0, 'created_at' => $now];
            $discussions[] = ['id' => $withHiddenPost, 'title' => 'With a hidden post', 'user_id' => self::AUTHOR, 'first_post_id' => $withHiddenPost, 'comment_count' => 1, 'created_at' => $now];

            $posts[] = ['id' => $hidden, 'discussion_id' => $hidden, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => $now];
            $posts[] = ['id' => $withHiddenPost, 'discussion_id' => $withHiddenPost, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => $now];
            $posts[] = ['id' => $hiddenPost, 'discussion_id' => $withHiddenPost, 'number' => 2, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => $now, 'hidden_at' => $now, 'hidden_user_id' => self::ADMIN];

            if ($tag) {
                foreach ([$hidden, $empty, $withHiddenPost] as $id) {
                    $discussionTag[] = ['discussion_id' => $id, 'tag_id' => $tag];
                }
            }
        }

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'Open', 'slug' => 'open', 'position' => 0],
                ['id' => 2, 'name' => 'Restricted, not granted', 'slug' => 'restricted-not-granted', 'position' => 1, 'is_restricted' => true],
                ['id' => 3, 'name' => 'Restricted, granted', 'slug' => 'restricted-granted', 'position' => 2, 'is_restricted' => true],
            ],
            User::class => [
                $this->normalUser(),
                ['id' => self::GLOBAL_MODERATOR, 'username' => 'global_moderator', 'email' => 'global_moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::TAG_MODERATOR, 'username' => 'tag_moderator', 'email' => 'tag_moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::AUTHOR, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Global moderator', 'name_plural' => 'Global moderators'],
                ['id' => 11, 'name_singular' => 'Tag moderator', 'name_plural' => 'Tag moderators'],
            ],
            'group_user' => [
                ['user_id' => self::GLOBAL_MODERATOR, 'group_id' => 10],
                ['user_id' => self::GLOBAL_MODERATOR, 'group_id' => 11],
                ['user_id' => self::TAG_MODERATOR, 'group_id' => 11],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag2.viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag3.viewForum'],
                ['group_id' => 10, 'permission' => 'discussion.hide'],
                ['group_id' => 10, 'permission' => 'discussion.hidePosts'],
                ['group_id' => 10, 'permission' => 'discussion.editPosts'],
                ['group_id' => 11, 'permission' => 'tag3.discussion.hide'],
                ['group_id' => 11, 'permission' => 'tag3.discussion.hidePosts'],
                ['group_id' => 11, 'permission' => 'tag3.discussion.editPosts'],
            ],
            Discussion::class => $discussions,
            Post::class => $posts,
            'discussion_tag' => $discussionTag,
        ]);
    }

    public static function actors(): array
    {
        $everywhere = [self::UNTAGGED, self::OPEN, self::NOT_GRANTED, self::GRANTED];

        return [
            'admin' => [self::ADMIN, $everywhere],
            'member' => [self::MEMBER, []],
            'global moderator' => [self::GLOBAL_MODERATOR, [self::UNTAGGED, self::OPEN, self::GRANTED]],
            'tag moderator' => [self::TAG_MODERATOR, [self::GRANTED]],
            'author' => [self::AUTHOR, $everywhere],
        ];
    }

    #[Test]
    #[DataProvider('actors')]
    public function hidden_and_empty_discussions_are_listed_where_the_actor_may_moderate(int $actor, array $places)
    {
        $expected = [];

        foreach ($places as $place) {
            $expected[] = self::HIDDEN + $place;
            $expected[] = self::EMPTY + $place;
        }

        $this->assertEqualsCanonicalizing($expected, $this->listIds('/api/discussions', ['filter' => ['hidden' => '1']], $actor));
    }

    #[Test]
    #[DataProvider('actors')]
    public function hidden_and_empty_discussions_are_shown_where_the_actor_may_moderate(int $actor, array $places)
    {
        foreach ([self::HIDDEN, self::EMPTY] as $kind) {
            $this->assertVisibleIn($places, '/api/discussions/', $kind, $actor);
        }
    }

    #[Test]
    #[DataProvider('actors')]
    public function hidden_posts_are_listed_where_the_actor_may_moderate(int $actor, array $places)
    {
        foreach ([self::UNTAGGED, self::OPEN, self::NOT_GRANTED, self::GRANTED] as $place) {
            $ids = $this->listIds('/api/posts', ['filter' => ['discussion' => (string) (self::WITH_HIDDEN_POST + $place)]], $actor);

            $expected = [self::WITH_HIDDEN_POST + $place];

            if (in_array($place, $places)) {
                $expected[] = self::HIDDEN_POST + $place;
            }

            $this->assertEqualsCanonicalizing($expected, $ids);
        }
    }

    #[Test]
    #[DataProvider('actors')]
    public function hidden_posts_are_shown_where_the_actor_may_moderate(int $actor, array $places)
    {
        $this->assertVisibleIn($places, '/api/posts/', self::HIDDEN_POST, $actor);
    }

    public static function abilities(): array
    {
        return [
            'hide' => ['hide', '/api/discussions/'.(self::HIDDEN + self::NOT_GRANTED)],
            'editPosts' => ['editPosts', '/api/discussions/'.(self::EMPTY + self::NOT_GRANTED)],
            'hidePosts' => ['hidePosts', '/api/posts/'.(self::HIDDEN_POST + self::NOT_GRANTED)],
        ];
    }

    #[Test]
    #[DataProvider('abilities')]
    public function each_ability_granted_in_the_tag_shows_only_its_own_content(string $ability, string $visiblePath)
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => 10, 'permission' => "tag2.discussion.$ability"],
            ],
        ]);

        foreach (self::abilities() as [, $path]) {
            $response = $this->send($this->request('GET', $path, ['authenticatedAs' => self::GLOBAL_MODERATOR]));

            $this->assertSame($path === $visiblePath ? 200 : 404, $response->getStatusCode(), $path);
        }
    }

    /**
     * @param int[] $places
     */
    private function assertVisibleIn(array $places, string $path, int $kind, int $actor): void
    {
        foreach ([self::UNTAGGED, self::OPEN, self::NOT_GRANTED, self::GRANTED] as $place) {
            $response = $this->send($this->request('GET', $path.($kind + $place), ['authenticatedAs' => $actor]));

            $this->assertSame(in_array($place, $places) ? 200 : 404, $response->getStatusCode(), $path.($kind + $place));
        }
    }

    /**
     * @return int[]
     */
    private function listIds(string $path, array $query, int $actor): array
    {
        $response = $this->send(
            $this->request('GET', $path, ['authenticatedAs' => $actor])->withQueryParams($query)
        );

        $body = $response->getBody()->getContents();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return array_map('intval', array_column(json_decode($body, true)['data'], 'id'));
    }
}
