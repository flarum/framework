<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration;

use Carbon\Carbon;
use Flarum\Audit\Testing\BuildsAuditRequests;
use Flarum\Audit\Testing\InteractsWithAuditLog;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;

class AuditTest extends TestCase
{
    use InteractsWithAuditLog;
    use BuildsAuditRequests;
    use RetrievesAuthorizedUsers;

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownAuditLog();
        }
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpAuditLog();

        $this->extension('flarum-audit', 'flarum-tags');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 10, 'title' => 'A', 'created_at' => Carbon::parse('2021-01-01T12:00:00+00:00')],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'One', 'slug' => 'one'],
                ['id' => 2, 'name' => 'Two', 'slug' => 'two'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 10, 'tag_id' => 1],
            ],
        ]);
    }

    #[Test]
    public function tagged()
    {
        $this->sendSuccessfulRequest('PATCH', '/api/discussions/10', [
            'json' => [
                'data' => [
                    'relationships' => [
                        'tags' => [
                            'data' => [
                                [
                                    'type' => 'tags',
                                    'id' => '2',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertLogExists('discussion.tagged', [
            'discussion_id' => 10,
            'old_tags' => ['one'],
            'new_tags' => ['two'],
        ]);
    }

    #[Test]
    public function create()
    {
        $response = $this->sendSuccessfulRequest('POST', '/api/tags', [
            'json' => [
                'data' => [
                    'attributes' => [
                        'name' => 'Three',
                        'slug' => 'three',
                        'description' => '',
                        'color' => '#000',
                    ],
                ],
            ],
        ], 201);

        $body = json_decode($response->getBody()->getContents(), true);

        $this->assertLogExists('tag.created', [
            'tag_id' => Arr::get($body, 'data.id'),
        ]);
    }

    #[Test]
    public function update()
    {
        $this->sendSuccessfulRequest('PATCH', '/api/tags/1', [
            'json' => [
                'data' => [
                    'attributes' => [
                        'name' => 'One One',
                    ],
                ],
            ],
        ]);

        $this->assertLogExists('tag.updated', [
            'tag_id' => 1,
        ]);
    }

    #[Test]
    public function delete()
    {
        $this->sendSuccessfulRequest('DELETE', '/api/tags/1', [], 204);

        $this->assertLogExists('tag.deleted', [
            'tag_id' => 1,
        ]);
    }

    #[Test]
    public function a_restricted_tag_and_its_discussions_are_left_out_of_the_log_of_those_who_cannot_see_them()
    {
        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Tag::class => [
                ['id' => 3, 'name' => 'Staff only', 'slug' => 'staff', 'is_restricted' => true],
            ],
            Discussion::class => [
                ['id' => 11, 'title' => 'Staff title', 'created_at' => Carbon::parse('2021-01-01T12:00:00+00:00'), 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 110, 'discussion_id' => 11, 'number' => 1, 'type' => 'comment', 'content' => '<t><p>Staff content</p></t>', 'created_at' => Carbon::parse('2021-01-01T12:00:00+00:00')],
            ],
            'discussion_tag' => [
                ['discussion_id' => 11, 'tag_id' => 3],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'flarum-audit.viewLimited'],
            ],
            'audit_log' => array_map(fn (int $id, array $payload): array => [
                'id' => $id,
                'actor_id' => 1,
                'client' => 'session',
                'action' => 'test',
                'payload' => json_encode($payload),
                'created_at' => '2022-01-01 12:00:00',
            ], [1001, 1002, 1003], [
                ['tag_id' => 1],
                ['tag_id' => 3],
                ['discussion_id' => 11, 'post_id' => 110],
            ]),
        ]);

        $log = function (int $actorId): array {
            $body = $this->send($this->request('GET', '/api/audit', ['authenticatedAs' => $actorId]))->getBody()->getContents();

            return [$body, Arr::keyBy(Arr::get(json_decode($body, true), 'data'), 'id')];
        };

        [$body, $entries] = $log(2);

        $this->assertStringNotContainsString('Staff', $body);
        $this->assertEquals('1', Arr::get($entries[1001], 'relationships.tag.data.id'));
        $this->assertNull(Arr::get($entries[1002], 'relationships.tag.data'));
        $this->assertEquals(['tag_id' => 3], Arr::get($entries[1002], 'attributes.payload'));

        [$body, $entries] = $log(1);

        $this->assertStringContainsString('Staff title', $body);
        $this->assertStringContainsString('Staff content', $body);
        $this->assertEquals('3', Arr::get($entries[1002], 'relationships.tag.data.id'));
    }

    /**
     * The test case itself fails a request that runs one query per record.
     */
    #[Test]
    public function the_tags_behind_the_entries_are_loaded_together()
    {
        $tags = $discussions = $posts = $taggings = $entries = [];
        $date = Carbon::parse('2021-01-01T12:00:00+00:00');

        foreach (range(100, 119) as $id) {
            $tags[] = ['id' => $id, 'name' => "Parent $id", 'slug' => "parent-$id", 'is_primary' => true, 'position' => $id];
            $tags[] = ['id' => $id + 100, 'name' => "Child $id", 'slug' => "child-$id", 'is_primary' => true, 'parent_id' => $id];
            $discussions[] = ['id' => $id, 'title' => "Discussion $id", 'created_at' => $date, 'comment_count' => 1];
            $posts[] = ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'type' => 'comment', 'content' => '<t><p>A</p></t>', 'created_at' => $date];
            $taggings[] = ['discussion_id' => $id, 'tag_id' => $id];
            $taggings[] = ['discussion_id' => $id, 'tag_id' => $id + 100];
            $entries[] = [
                'id' => $id,
                'actor_id' => 1,
                'client' => 'session',
                'action' => 'test',
                'payload' => json_encode(['discussion_id' => $id, 'post_id' => $id, 'tag_id' => $id + 100]),
                'created_at' => '2022-01-01 12:00:00',
            ];
        }

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Tag::class => $tags,
            Discussion::class => $discussions,
            Post::class => $posts,
            'discussion_tag' => $taggings,
            'audit_log' => $entries,
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'flarum-audit.viewLimited'],
            ],
        ]);

        $response = $this->send($this->request('GET', '/api/audit', ['authenticatedAs' => 2]));
        $document = json_decode($response->getBody()->getContents(), true);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('219', Arr::get($document, 'data.0.relationships.tag.data.id'));
        $this->assertEquals('119', Arr::get($document, 'data.0.relationships.post.data.id'));
    }
}
