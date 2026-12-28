<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Sticky\tests\integration\api;

use Carbon\Carbon;
use Closure;
use Flarum\Api\Endpoint\Index;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Sort\SortColumn;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Schema\Sort;

class StickyWithCustomDefaultSortTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-sticky');

        $discussion = fn (int $id, int $comments, bool $sticky): array => [
            'id' => $id, 'title' => "Discussion $id", 'created_at' => Carbon::now()->addMinutes($id), 'last_posted_at' => Carbon::now()->addMinutes($id),
            'user_id' => 1, 'first_post_id' => 1, 'comment_count' => $comments, 'is_sticky' => $sticky, 'last_post_number' => 1,
        ];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'reader', 'email' => 'reader@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                $discussion(1, 5, false),
                $discussion(2, 1, true),
                $discussion(3, 9, false),
                $discussion(4, 7, false),
                $discussion(5, 3, true),
            ],
            // Positions order the discussions with the same IDs like their comment counts do.
            Tag::class => array_map(
                fn (int $id, int $position): array => ['id' => $id, 'name' => "Tag $id", 'slug' => "tag-$id", 'position' => $position, 'last_posted_at' => Carbon::now()],
                [1, 2, 3, 4, 5],
                [5, 1, 9, 7, 3]
            ),
            'discussion_user' => [
                ['discussion_id' => 2, 'user_id' => 3, 'last_read_post_number' => 1],
            ],
        ]);

        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->sorts(fn (): array => [
                    SortColumn::make('plain')->column('comment_count'),
                    SortColumn::make('qualified')->column('discussions.comment_count'),
                    new CallbackSort('raw', function ($query, $direction): void {
                        $column = $query->getGrammar()->wrap('discussions.comment_count');
                        $query->orderByRaw("$column + ? $direction", [1]);
                    }),
                    new CallbackSort('listed', fn ($query) => $query->inOrderOf('id', [3, 4, 1, 5, 2])),
                    new CallbackSort('joined', fn ($query, $direction) => $query->join('tags', 'tags.id', '=', 'discussions.id')->orderBy('position', $direction)),
                ])
        );
    }

    /** @return array<string, array{string, bool, int, int[]}> */
    public static function defaultSorts(): array
    {
        $cases = [];

        foreach (['plain' => true, 'qualified' => true, 'raw' => false, 'listed' => false, 'joined' => false] as $sort => $union) {
            $cases["$sort, both stickies unread"] = [$sort, $union, 2, [5, 2, 3, 4, 1]];
            $cases["$sort, one sticky read"] = [$sort, $union, 3, [5, 3, 4, 1, 2]];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('defaultSorts')]
    public function unread_stickies_are_pinned_above_a_custom_default_sort(string $sort, bool $union, int $actor, array $expected)
    {
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Index::class, fn (Index $endpoint): Index => $endpoint->defaultSort("-$sort"))
        );

        $this->database()->enableQueryLog();

        $this->assertEquals($expected, $this->discussions($actor));
        $this->assertListedWithUnion($union);

        $this->assertEquals(array_slice($expected, 1, 2), $this->discussions($actor, ['limit' => 2, 'offset' => 1]));
        $this->assertListedWithUnion($union);
    }

    /** The union is what lets the list use an index, so only orders it can't take go without. */
    protected function assertListedWithUnion(bool $union): void
    {
        // The log starts over with each request.
        $listings = array_values(array_filter(
            array_column($this->database()->getQueryLog(), 'query'),
            fn (string $sql): bool => str_contains($sql, 'is_unread_sticky')
        ));

        $this->assertCount(1, $listings);
        $this->assertSame($union, str_contains($listings[0], ' union '), $listings[0]);
    }

    /** @return string[] */
    protected function discussions(int $actor, array $page = []): array
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => $actor])
                ->withQueryParams($page !== [] ? ['page' => $page] : [])
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $document = json_decode($body, true);

        $this->assertEquals(5, $document['meta']['page']['total']);

        return Arr::pluck($document['data'], 'id');
    }
}

class CallbackSort extends Sort
{
    public function __construct(string $name, protected Closure $callback)
    {
        parent::__construct($name);
    }

    public function apply(object $query, string $direction, Context $context): void
    {
        ($this->callback)($query, $direction);
    }
}
