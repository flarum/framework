<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\discussions;

use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class TagVisibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');
        $this->extend(
            (new Extend\ModelVisibility(Tag::class))
                ->scope(function (User $actor, Builder $query): void {
                    if (! $actor->isAdmin()) {
                        $query->whereNotIn('tags.id', [2, 3]);
                    }
                })
        );

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Tag::class => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'position' => 0, 'last_posted_discussion_id' => 2],
                ['id' => 2, 'name' => 'Secondary', 'slug' => 'secondary', 'is_restricted' => true],
                ['id' => 3, 'name' => 'Parent', 'slug' => 'parent', 'position' => 1, 'is_restricted' => true],
                ['id' => 4, 'name' => 'Child', 'slug' => 'child', 'position' => 0, 'parent_id' => 3],
            ],
            'group_permission' => [
                ['group_id' => Group::GUEST_ID, 'permission' => 'tag2.viewForum'],
                ['group_id' => Group::GUEST_ID, 'permission' => 'tag3.viewForum'],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'First', 'user_id' => 1, 'comment_count' => 1, 'last_post_id' => 1],
                ['id' => 2, 'title' => 'Latest', 'user_id' => 1, 'comment_count' => 1, 'last_post_id' => 2],
                ['id' => 3, 'title' => 'Child', 'user_id' => 1, 'comment_count' => 1, 'last_post_id' => 3],
                ['id' => 4, 'title' => 'Child only', 'user_id' => 1, 'comment_count' => 1, 'last_post_id' => 4],
            ],
            Post::class => array_map(fn (int $id): array => [
                'id' => $id, 'discussion_id' => $id, 'user_id' => 1, 'type' => 'comment', 'content' => '<t>Text</t>',
            ], [1, 2, 3, 4]),
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 2],
                ['discussion_id' => 3, 'tag_id' => 3],
                ['discussion_id' => 3, 'tag_id' => 4],
                ['discussion_id' => 4, 'tag_id' => 4],
            ],
        ]);
    }

    #[Test]
    public function marking_a_discussion_read_returns_only_visible_tags(): void
    {
        $response = $this->send(
            $this->request('PATCH', '/api/discussions/2', [
                'authenticatedAs' => 2,
                'json' => ['data' => ['attributes' => ['lastReadPostNumber' => 1]]],
            ])->withQueryParams(['include' => 'tags'])
        );

        $this->assertSame(200, $response->getStatusCode());
        $document = json_decode((string) $response->getBody(), true);

        $this->assertSame(['1'], array_column($document['data']['relationships']['tags']['data'], 'id'));
        $this->assertSame(['1'], array_column($document['included'], 'id'));
    }

    #[Test]
    public function a_guests_view_of_the_latest_discussion_has_only_visible_tags(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions/1')
                ->withQueryParams(['include' => 'tags.lastPostedDiscussion.tags'])
        );

        $this->assertSame(200, $response->getStatusCode());
        $included = collect(json_decode((string) $response->getBody(), true)['included']);
        $latest = $included->firstWhere('type', 'discussions');

        $this->assertSame('2', $latest['id']);
        $this->assertSame(['1'], array_column($latest['relationships']['tags']['data'], 'id'));
        $this->assertSame(['1'], $included->where('type', 'tags')->pluck('id')->all());
    }

    #[Test]
    public function hidden_tags_still_restrict_replies(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions/2', ['authenticatedAs' => 2])
                ->withQueryParams(['include' => 'tags'])
        );

        $this->assertSame(200, $response->getStatusCode());
        $discussion = json_decode((string) $response->getBody(), true)['data'];
        $this->assertFalse($discussion['attributes']['canReply']);
        $this->assertSame(['1'], array_column($discussion['relationships']['tags']['data'], 'id'));
    }

    #[Test]
    public function a_hidden_parent_still_restricts_its_child(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/tags/4', ['authenticatedAs' => 2])
                ->withQueryParams(['include' => 'parent'])
        );

        $this->assertSame(200, $response->getStatusCode());
        $child = json_decode((string) $response->getBody(), true)['data'];
        $this->assertNull($child['relationships']['parent']['data']);
        $this->assertFalse($child['attributes']['canStartDiscussion']);
        $this->assertFalse($child['attributes']['canAddToDiscussion']);
    }

    public static function missingParentRequests(): array
    {
        return [
            'create' => ['POST', '/api/discussions'],
            'retag' => ['PATCH', '/api/discussions/1'],
            'unchanged child without parent' => ['PATCH', '/api/discussions/4'],
        ];
    }

    #[Test]
    #[DataProvider('missingParentRequests')]
    public function validation_does_not_name_a_hidden_parent(string $method, string $url): void
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag3.startDiscussion'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'discussion.tag'],
            ],
        ]);

        $data = [
            'type' => 'discussions',
            'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '4']]]],
        ];
        if ($method === 'POST') {
            $data['attributes'] = ['title' => 'New discussion', 'content' => 'First post'];
        }

        $response = $this->send($this->request($method, $url, [
            'authenticatedAs' => 2,
            'json' => ['data' => $data],
        ]));

        $this->assertSame(422, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringNotContainsString('Parent', $body);
        $error = json_decode($body, true)['errors'][0];
        $this->assertSame('/data/relationships/tags', $error['source']['pointer']);
        $this->assertSame('The tag "Child" cannot be used for this discussion.', $error['detail']);
    }

    public static function parentIncludes(): array
    {
        return [
            'nested parent' => ['lastPost.discussion.tags.parent', null, null],
            'linkage only' => ['tags', 2, null],
            'unloaded hidden parent' => ['lastPost.discussion.tags', 2, null, true],
            'unloaded visible parent' => ['lastPost.discussion.tags', 1, ['type' => 'tags', 'id' => '3'], true],
            'unassigned hidden parent' => ['lastPost.discussion.tags', 2, null, true, 4],
            'unassigned visible parent' => ['lastPost.discussion.tags', 1, ['type' => 'tags', 'id' => '3'], true, 4],
            'visible parent' => ['tags', 1, ['type' => 'tags', 'id' => '3']],
        ];
    }

    #[Test]
    #[DataProvider('parentIncludes')]
    public function parent_linkage_respects_visibility(string $include, ?int $actor, ?array $expected, bool $sparse = false, int $discussionId = 3): void
    {
        $query = ['include' => $include];
        if ($sparse) {
            $query['fields'] = ['discussions' => 'lastPost,tags', 'tags' => 'name,parent', 'posts' => 'discussion'];
            $this->database()->enableQueryLog();
        }

        $response = $this->send(
            $this->request('GET', "/api/discussions/$discussionId", ['authenticatedAs' => $actor])
                ->withQueryParams($query)
        );

        $this->assertSame(200, $response->getStatusCode());
        $tags = collect(json_decode((string) $response->getBody(), true)['included'])->where('type', 'tags')->keyBy('id');
        $this->assertSame($expected, $tags[4]['relationships']['parent']['data']);
        $this->assertSame($expected !== null && $discussionId === 3, $tags->has(3));

        if ($sparse) {
            $db = $this->database();
            $table = $db->getQueryGrammar()->wrapTable('tags');
            $lookups = array_filter($db->getQueryLog(), fn (array $query): bool => str_starts_with($query['query'], "select * from $table where "));
            $this->assertCount($discussionId === 3 ? 0 : 1, $lookups);
        }
    }
}
