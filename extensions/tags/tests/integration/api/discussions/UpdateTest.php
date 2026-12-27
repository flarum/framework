<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Tags\Testing\RetrievesRepresentativeTags;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class UpdateTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use RetrievesRepresentativeTags;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->prepareDatabase([
            Tag::class => $this->tags(),
            User::class => [
                $this->normalUser(),
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag5.viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag8.viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag8.startDiscussion'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag11.viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag11.startDiscussion'],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Discussion with post', 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => Carbon::now()->subDay()],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Text</p></t>'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1]
            ]
        ]);
    }

    #[Test]
    public function user_cant_change_tags_without_setting()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 2]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_cant_change_tags_when_set_to_never()
    {
        // The Permissions page saves "Never" as 0 minutes.
        $this->setting('allow_tag_change', '0');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 2]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_can_change_tags_without_setting()
    {
        $this->setting('allow_tag_change', '-1');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 2]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function admin_can_add_primary_tag_beyond_limit()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 1],
                                    ['type' => 'tags', 'id' => 2]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function user_cant_add_primary_tag_beyond_limit()
    {
        $this->setting('allow_tag_change', '-1');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 1],
                                    ['type' => 'tags', 'id' => 2]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function user_cant_add_tag_where_can_view_but_cant_start()
    {
        $this->setting('allow_tag_change', '-1');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 5]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function user_can_add_tag_where_can_view_and_can_start()
    {
        $this->setting('allow_tag_change', '-1');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 1],
                                    ['type' => 'tags', 'id' => 11]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function user_cant_add_child_tag_without_parent_tag()
    {
        $this->setting('allow_tag_change', '-1');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 4]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode(), $response->getBody());
    }

    #[Test]
    #[DataProvider('tagsLeavingAChildWithoutItsParent')]
    public function a_child_tag_needs_its_parent_whoever_changes_the_tags(int $userId, bool $bypassTagCounts, array $currentTagIds, array $newTagIds): void
    {
        $this->setting('allow_tag_change', '-1');

        $this->prepareDatabase([
            'group_permission' => $bypassTagCounts ? [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'bypassTagCounts'],
            ] : [],
            'discussion_tag' => array_map(fn (int $id): array => ['discussion_id' => 1, 'tag_id' => $id], $currentTagIds),
        ]);

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => $userId,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => array_map(fn (int $id): array => ['type' => 'tags', 'id' => $id], $newTagIds),
                            ],
                        ],
                    ],
                ],
            ])
        );

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(422, $response->getStatusCode(), json_encode($body));
        $this->assertEquals('/data/relationships/tags', $body['errors'][0]['source']['pointer']);
        $this->assertEquals('The tag "Primary 2 Child 2" can only be used together with its parent tag, "Primary 2".', $body['errors'][0]['detail']);
    }

    public static function tagsLeavingAChildWithoutItsParent(): array
    {
        return [
            'admin adding a child' => [1, false, [], [1, 4]],
            'member adding a child' => [2, false, [], [1, 4]],
            'member who bypasses tag counts adding a child' => [2, true, [], [1, 4]],
            'removing the parent' => [1, false, [2, 4], [1, 4]],
            'keeping a child that already lacked its parent' => [1, false, [4], [1, 4, 9]],
            'sending unchanged tags that already lacked the parent' => [1, false, [4], [1, 4]],
        ];
    }

    #[Test]
    public function user_can_add_child_tag_with_parent_tag()
    {
        $this->setting('allow_tag_change', '-1');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 2],
                                    ['type' => 'tags', 'id' => 3]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function primary_tag_required_by_default()
    {
        $this->setting('allow_tag_change', '-1');

        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 11]
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function user_with_bypass_permission_can_exceed_primary_tag_limit_in_restricted_tag()
    {
        $this->setting('allow_tag_change', '-1');

        $this->prepareDatabase([
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'bypassTagCounts'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag6.viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag6.startDiscussion'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag6.discussion.tag'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag12.viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag12.startDiscussion'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'tag12.discussion.tag'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 6],
            ],
        ]);

        // max_primary_tags defaults to 1; the user sets 2 restricted primary tags
        $response = $this->send(
            $this->request('PATCH', '/api/discussions/1', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'relationships' => [
                            'tags' => [
                                'data' => [
                                    ['type' => 'tags', 'id' => 6],
                                    ['type' => 'tags', 'id' => 12],
                                ]
                            ]
                        ]
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }
}
