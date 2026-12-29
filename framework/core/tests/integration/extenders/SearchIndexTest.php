<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Search\IndexerInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SearchIndexTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'DISCUSSION 1', 'created_at' => Carbon::now()->subDays(1)->toDateTimeString(), 'hidden_at' => null, 'comment_count' => 1, 'user_id' => 1, 'first_post_id' => 1],
                ['id' => 2, 'title' => 'DISCUSSION 2', 'created_at' => Carbon::now()->subDays(2)->toDateTimeString(), 'hidden_at' => Carbon::now(), 'comment_count' => 1, 'user_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<r><p>content</p></r>', 'hidden_at' => null],
                ['id' => 2, 'number' => 2, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<r><p>content</p></r>', 'hidden_at' => Carbon::now()],
            ],
        ]);
    }

    public static function modelProvider(): array
    {
        return [
            ['discussions', Discussion::class, [
                'title' => 'test',
                'content' => 'test!',
            ]],
            ['posts', CommentPost::class, [
                'content' => 'test!!',
            ]],
        ];
    }

    #[DataProvider('modelProvider')]
    public function test_indexer_triggered_on_create(string $type, string $modelClass, array $attributes)
    {
        $this->extend(
            (new Extend\SearchIndex())
                ->indexer($modelClass, TestIndexer::class)
        );

        // Create discussion
        $response = $this->send(
            $this->request('POST', "/api/$type", [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => $type,
                        'attributes' => $attributes,
                        'relationships' => ($type === 'posts' ? [
                            'discussion' => [
                                'data' => [
                                    'type' => 'discussions',
                                    'id' => 1,
                                ],
                            ],
                        ] : []),
                    ]
                ],
            ]),
        );

        Assert::assertEquals('save', TestIndexer::$triggered, $response->getBody()->getContents());
    }

    #[DataProvider('modelProvider')]
    public function test_indexer_triggered_on_save(string $type, string $modelClass, array $attributes)
    {
        $this->extend(
            (new Extend\SearchIndex())
                ->indexer($modelClass, TestIndexer::class)
        );

        // Rename discussion
        $response = $this->send(
            $this->request('PATCH', "/api/$type/1", [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => $type,
                        'attributes' => $type === 'discussions' ? array_diff_key($attributes, ['content' => null]) : $attributes,
                    ]
                ],
            ]),
        );

        Assert::assertEquals('save', TestIndexer::$triggered, $response->getBody()->getContents());
    }

    #[DataProvider('modelProvider')]
    public function test_indexer_triggered_on_delete(string $type, string $modelClass, array $attributes)
    {
        $this->extend(
            (new Extend\SearchIndex())
                ->indexer($modelClass, TestIndexer::class)
        );

        // Delete discussion
        $response = $this->send(
            $this->request('DELETE', "/api/$type/1", [
                'authenticatedAs' => 1,
                'json' => [],
            ]),
        );

        Assert::assertEquals('delete', TestIndexer::$triggered, $response->getBody()->getContents());
    }

    #[Test]
    #[DataProvider('modelProvider')]
    public function rolled_back_deletes_do_not_change_the_index(string $type, string $modelClass, array $attributes): void
    {
        $this->extend((new Extend\SearchIndex())->indexer($modelClass, TestIndexer::class));
        $database = $this->database();

        $database->beginTransaction();

        try {
            $response = $this->send($this->request('DELETE', "/api/$type/1", ['authenticatedAs' => 1]));
            $this->assertSame(204, $response->getStatusCode());
        } finally {
            $database->rollBack();
        }

        $this->assertNull(TestIndexer::$triggered);
    }

    #[DataProvider('modelProvider')]
    public function test_indexer_triggered_on_hide(string $type, string $modelClass, array $attributes)
    {
        $this->extend(
            (new Extend\SearchIndex())
                ->indexer($modelClass, TestIndexer::class)
        );

        // Hide discussion
        $response = $this->send(
            $this->request('PATCH', "/api/$type/1", [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => $type,
                        'attributes' => [
                            'isHidden' => true
                        ]
                    ]
                ],
            ]),
        );

        Assert::assertEquals('delete', TestIndexer::$triggered, $response->getBody()->getContents());
    }

    #[DataProvider('modelProvider')]
    public function test_indexer_triggered_on_restore(string $type, string $modelClass, array $attributes)
    {
        $this->extend(
            (new Extend\SearchIndex())
                ->indexer($modelClass, TestIndexer::class)
        );

        // Restore discussion
        $response = $this->send(
            $this->request('PATCH', "/api/$type/2", [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => $type,
                        'attributes' => [
                            'isHidden' => false
                        ]
                    ]
                ],
            ]),
        );

        Assert::assertEquals('save', TestIndexer::$triggered, $response->getBody()->getContents());
    }

    protected function tearDown(): void
    {
        TestIndexer::$triggered = null;

        parent::tearDown();
    }
}

class TestIndexer implements IndexerInterface
{
    public static ?string $triggered = null;

    public static function index(): string
    {
        return 'test';
    }

    public function save(array $models): void
    {
        self::$triggered = 'save';
    }

    public function delete(array $models): void
    {
        self::$triggered = 'delete';
    }

    public function build(): void
    {
        //
    }

    public function flush(): void
    {
        //
    }
}
