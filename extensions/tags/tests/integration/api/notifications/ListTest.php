<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\notifications;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Notification\Blueprint\DiscussionRenamedBlueprint;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ListTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->extend(
            (new Extend\Notification())->type(PostSubjectBlueprint::class, ['alert']),
            // The policy must still deny replies because of tags the reader can't see.
            (new Extend\ModelVisibility(Tag::class))
                ->scope(function (User $actor, Builder $query): void {
                    if (! $actor->isAdmin()) {
                        $query->whereNotIn('tags.id', [1, 9]);
                    }
                })
        );

        $now = Carbon::now();

        // Discussions 1 to 8 are subjects themselves, 9 to 16 through their
        // first post. Each has a child tag of its own, under a shared parent.
        $discussions = range(1, 16);

        // Members can see the discussions in these tags, but not reply to them.
        $restricted = [1, 9];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ...array_map(fn (int $id): array => [
                    'id' => 100 + $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'password' => '', 'is_email_confirmed' => 1,
                ], $discussions),
            ],
            Tag::class => [
                ['id' => 100, 'name' => 'Parent', 'slug' => 'parent', 'position' => 0, 'parent_id' => null],
                ...array_map(fn (int $id): array => [
                    'id' => $id, 'name' => "Tag $id", 'slug' => "tag-$id", 'position' => $id, 'parent_id' => 100,
                    'is_restricted' => in_array($id, $restricted),
                ], $discussions),
            ],
            'group_permission' => array_map(fn (int $id): array => [
                'group_id' => Group::MEMBER_ID, 'permission' => "tag$id.viewForum",
            ], $restricted),
            Discussion::class => array_map(fn (int $id): array => [
                'id' => $id, 'title' => "Discussion $id", 'created_at' => $now, 'last_posted_at' => $now,
                'user_id' => 100 + $id, 'first_post_id' => $id, 'comment_count' => 1,
            ], $discussions),
            Post::class => array_map(fn (int $id): array => [
                'id' => $id, 'number' => 1, 'discussion_id' => $id, 'created_at' => $now,
                'user_id' => 100 + $id, 'type' => 'comment', 'content' => '<t><p>Text</p></t>',
            ], $discussions),
            'discussion_tag' => array_merge(...array_map(fn (int $id): array => [
                ['discussion_id' => $id, 'tag_id' => 100],
                ['discussion_id' => $id, 'tag_id' => $id],
            ], $discussions)),
            Notification::class => array_merge(...array_map(fn (int $userId): array => array_map(fn (int $id): array => [
                'user_id' => $userId, 'from_user_id' => 100 + $id, 'subject_id' => $id, 'created_at' => $now,
                'type' => $id <= 8 ? 'discussionRenamed' : 'postSubject',
            ], $discussions), [1, 2])),
        ]);
    }

    #[Test]
    #[DataProvider('requests')]
    public function loads_the_tags_of_the_discussions_together(int $actorId, ?string $include): void
    {
        $queries = $this->list($actorId, $include)['queries'];

        $this->assertCount(
            1,
            preg_grep('/["`]?(\w+_)?discussion_tag["`]?\.["`]?discussion_id["`]? (=|in)/i', $queries),
            'The discussions\' tags should take one query.'
        );
    }

    public static function requests(): array
    {
        return [
            'member' => [2, null],
            'admin' => [1, null],
            'member, without the posts\' discussions' => [2, 'subject'],
        ];
    }

    #[Test]
    public function permissions_follow_the_tags(): void
    {
        $discussions = array_filter(
            $this->list(2)['body']['included'],
            fn (array $resource): bool => $resource['type'] === 'discussions'
        );

        $this->assertCount(16, $discussions);

        foreach ($discussions as $discussion) {
            $this->assertSame(
                ! in_array($discussion['id'], ['1', '9']),
                $discussion['attributes']['canReply'],
                "Discussion {$discussion['id']}"
            );
            $this->assertArrayNotHasKey('tags', $discussion['relationships'] ?? []);
        }
    }

    /** @return array{queries: string[], body: array} */
    protected function list(int $actorId, ?string $include = null): array
    {
        $db = $this->database();
        $db->enableQueryLog();

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => $actorId])
                ->withQueryParams(array_filter(['include' => $include]))
        );

        $body = (string) $response->getBody();
        $this->assertEquals(200, $response->getStatusCode(), $body);

        $body = json_decode($body, true);
        $this->assertCount(16, $body['data']);

        $queries = array_column($db->getQueryLog(), 'query');
        $db->flushQueryLog();

        return compact('queries', 'body');
    }
}

class PostSubjectBlueprint extends DiscussionRenamedBlueprint
{
    public static function getType(): string
    {
        return 'postSubject';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }
}
