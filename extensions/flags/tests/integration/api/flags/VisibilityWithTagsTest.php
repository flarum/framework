<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Flags\Tests\integration\api\flags;

use Flarum\Discussion\Discussion;
use Flarum\Flags\Flag;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;

/**
 * The flags someone is shown must be those on the discussions where the tags
 * policy lets them `viewFlags`. Discussion, post and flag share an ID here.
 */
class VisibilityWithTagsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const array DISCUSSION_TAGS = [
        1 => [],
        2 => ['open'],
        3 => ['no-flags'],
        4 => ['flags'],
        5 => ['open', 'no-flags'],
        6 => ['flags', 'no-flags'],
        7 => ['open', 'flags'],
        8 => ['open', 'flags-child'],
        9 => ['flags-child-of-no-flags'],
        10 => ['open', 'flags-child-of-no-flags'],
    ];

    private const array TAG_IDS = ['open' => 1, 'no-flags' => 2, 'flags' => 3, 'flags-child' => 4, 'flags-child-of-no-flags' => 5];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-tags');

        $ids = array_keys(self::DISCUSSION_TAGS);
        $pivot = [];

        foreach (self::DISCUSSION_TAGS as $id => $tags) {
            foreach ($tags as $tag) {
                $pivot[] = ['discussion_id' => $id, 'tag_id' => self::TAG_IDS[$tag]];
            }
        }

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'Open', 'slug' => 'open', 'position' => 0],
                ['id' => 2, 'name' => 'Restricted, no flags', 'slug' => 'no-flags', 'position' => 1, 'is_restricted' => true],
                ['id' => 3, 'name' => 'Restricted, flags', 'slug' => 'flags', 'position' => 2, 'is_restricted' => true],
                ['id' => 4, 'name' => 'Restricted child, flags', 'slug' => 'flags-child', 'position' => 0, 'parent_id' => 1, 'is_restricted' => true],
                ['id' => 5, 'name' => 'Restricted child of no flags, flags', 'slug' => 'flags-child-of-no-flags', 'position' => 0, 'parent_id' => 2, 'is_restricted' => true],
            ],
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'tagmod', 'email' => 'tagmod@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'Tag mod', 'name_plural' => 'Tag mods'],
            ],
            'group_user' => [
                ['group_id' => Group::MODERATOR_ID, 'user_id' => 3],
                ['group_id' => 100, 'user_id' => 4],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'discussion.viewFlags'],
                ...Arr::flatten(array_map(fn (int $group): array => [
                    ['group_id' => $group, 'permission' => 'tag2.viewForum'],
                    ['group_id' => $group, 'permission' => 'tag3.viewForum'],
                    ['group_id' => $group, 'permission' => 'tag3.discussion.viewFlags'],
                    ['group_id' => $group, 'permission' => 'tag4.viewForum'],
                    ['group_id' => $group, 'permission' => 'tag4.discussion.viewFlags'],
                    ['group_id' => $group, 'permission' => 'tag5.viewForum'],
                    ['group_id' => $group, 'permission' => 'tag5.discussion.viewFlags'],
                ], [Group::MODERATOR_ID, 100]), 1),
            ],
            Discussion::class => array_map(fn (int $id): array => ['id' => $id, 'title' => "Discussion $id", 'user_id' => 1, 'comment_count' => 1, 'first_post_id' => $id], $ids),
            'discussion_tag' => $pivot,
            Post::class => array_map(fn (int $id): array => ['id' => $id, 'discussion_id' => $id, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p></p></t>'], $ids),
            Flag::class => array_map(fn (int $id): array => ['id' => $id, 'post_id' => $id, 'user_id' => 2, 'created_at' => Carbon::now()], $ids),
        ]);
    }

    /**
     * @return int[]
     */
    private function listedFlags(int $actorId): array
    {
        $response = $this->send($this->request('GET', '/api/flags', ['authenticatedAs' => $actorId]));
        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return array_map(intval(...), Arr::pluck(json_decode($body, true)['data'], 'id'));
    }

    /**
     * @return int[]
     */
    private function flagsIncludedWithPosts(int $actorId): array
    {
        $response = $this->send($this->request('GET', '/api/posts', ['authenticatedAs' => $actorId]));
        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $flags = array_filter(json_decode($body, true)['included'] ?? [], fn (array $resource): bool => $resource['type'] === 'flags');

        return array_map(intval(...), array_values(Arr::pluck($flags, 'id')));
    }

    /**
     * @param int[] $expected
     */
    private function assertSeesFlags(array $expected, int $actorId): void
    {
        $this->assertEqualsCanonicalizing($expected, $this->listedFlags($actorId));
        $this->assertEqualsCanonicalizing($expected, $this->flagsIncludedWithPosts($actorId));

        $actor = User::findOrFail($actorId);
        $allowed = Discussion::query()->get()->filter(fn (Discussion $discussion) => $actor->can('viewFlags', $discussion))->values();

        $this->assertEqualsCanonicalizing($expected, $allowed->modelKeys(), 'The flags shown differ from what the policy allows.');
    }

    #[Test]
    public function moderator_needs_every_restricted_tag_to_grant_it()
    {
        $this->assertSeesFlags([1, 2, 4, 7, 8, 9, 10], 3);
    }

    #[Test]
    public function moderator_of_some_tags_only_sees_flags_there()
    {
        $this->assertSeesFlags([4, 7, 8, 9, 10], 4);
    }

    #[Test]
    public function admin_sees_all_flags()
    {
        $this->assertSeesFlags([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 1);
    }

    #[Test]
    public function regular_user_sees_none()
    {
        $this->assertSeesFlags([], 2);
    }
}
