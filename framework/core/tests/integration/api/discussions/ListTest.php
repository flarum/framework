<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ListTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => __CLASS__, 'created_at' => Carbon::createFromDate(1975, 5, 21)->toDateTimeString(), 'last_posted_at' => Carbon::createFromDate(1975, 5, 21)->toDateTimeString(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1],
                ['id' => 2, 'title' => 'lightsail in title', 'created_at' => Carbon::createFromDate(1985, 5, 21)->toDateTimeString(), 'last_posted_at' => Carbon::createFromDate(1985, 5, 21)->toDateTimeString(), 'user_id' => 2, 'comment_count' => 1],
                ['id' => 3, 'title' => 'not in title', 'created_at' => Carbon::createFromDate(1995, 5, 21)->toDateTimeString(), 'last_posted_at' => Carbon::createFromDate(1995, 5, 21)->toDateTimeString(), 'user_id' => 2, 'comment_count' => 1],
                ['id' => 4, 'title' => 'hidden', 'created_at' => Carbon::createFromDate(2005, 5, 21)->toDateTimeString(), 'last_posted_at' => Carbon::createFromDate(2005, 5, 21)->toDateTimeString(), 'hidden_at' => Carbon::now()->toDateTimeString(), 'user_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'created_at' => Carbon::createFromDate(1975, 5, 21)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>'],
                ['id' => 2, 'discussion_id' => 2, 'created_at' => Carbon::createFromDate(1985, 5, 21)->toDateTimeString(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>not in text</p></t>'],
                ['id' => 3, 'discussion_id' => 3, 'created_at' => Carbon::createFromDate(1995, 5, 21)->toDateTimeString(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>lightsail in text</p></t>'],
                ['id' => 4, 'discussion_id' => 4, 'created_at' => Carbon::createFromDate(2005, 5, 21)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>lightsail in text</p></t>'],
            ],
            User::class => [
                $this->normalUser(),
            ]
        ]);
    }

    /**
     * Mark some discussions, but not others, as read to test that filter/gambit.
     */
    protected function read()
    {
        $user = User::find(2);
        $user->marked_all_as_read_at = Carbon::createFromDate(1990, 0, 0)->toDateTimeString();
        $user->save();
    }

    #[Test]
    public function shows_index_for_guest()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
        );

        $this->assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getBody()->getContents(), true);

        $this->assertEquals(3, count($data['data']));
    }

    #[Test]
    public function author_filter_works()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['author' => 'normal'],
                'include' => 'mostRelevantPost',
            ])
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $data = json_decode($body, true)['data'];

        // Order-independent comparison
        $this->assertEqualsCanonicalizing(['2', '3'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function author_filter_works_negated()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['-author' => 'normal'],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEquals(['1'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    public static function slugDriverProvider(): array
    {
        return [
            'username driver (default)' => ['username', 'normal', ['2', '3']],
            'id driver' => ['id', '2', ['2', '3']],
            'id_with_display_name driver' => ['id_with_display_name', '2-normal', ['2', '3']],
        ];
    }

    #[Test]
    #[DataProvider('slugDriverProvider')]
    public function author_filter_works_with_slug_driver(string $driver, string $slug, array $expectedIds): void
    {
        $this->setting('slug_driver_Flarum\\User\\User', $driver);

        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['author' => $slug],
                'include' => 'mostRelevantPost',
            ])
        );

        $body = $response->getBody()->getContents();
        $this->assertEquals(200, $response->getStatusCode(), $body);

        $data = json_decode($body, true)['data'];
        $this->assertEqualsCanonicalizing($expectedIds, Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function author_filter_negation_works_with_id_slug_driver(): void
    {
        $this->setting('slug_driver_Flarum\\User\\User', 'id');

        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['-author' => '2'],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];
        $this->assertEquals(['1'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function created_filter_works_with_date()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['created' => '1995-05-21'],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($body = $response->getBody()->getContents(), true)['data'] ?? null;

        $this->assertEquals(200, $response->getStatusCode(), $body);

        // Order-independent comparison
        $this->assertEquals(['3'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function created_filter_works_negated_with_date()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['-created' => '1995-05-21'],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEqualsCanonicalizing(['1', '2'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function created_filter_works_with_range()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['created' => '1980-05-21..2000-05-21'],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEqualsCanonicalizing(['2', '3'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function created_filter_works_negated_with_range()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
            ->withQueryParams([
                'filter' => ['-created' => '1980-05-21..2000-05-21'],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEquals(['1'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    /** @return array<string, array{string, string, string[]}> */
    public static function rangesAroundTheirEndDate(): array
    {
        return [
            'ending on the day' => ['created', '1985-05-21..1995-05-21', ['2', '3']],
            'only that day' => ['created', '1995-05-21..1995-05-21', ['3']],
            'ending the day before' => ['created', '1985-05-21..1995-05-20', ['2']],
            'ending just before midnight' => ['created', '1975-05-21..1985-05-20', ['1']],
            'negated, ending just before midnight' => ['-created', '1975-05-21..1985-05-20', ['2', '3']],
            'negated, ending on the day' => ['-created', '1985-05-21..1995-05-21', ['1']],
            'negated, ending the day before' => ['-created', '1985-05-21..1995-05-20', ['1', '3']],
        ];
    }

    #[Test]
    #[DataProvider('rangesAroundTheirEndDate')]
    public function created_filter_range_includes_the_whole_end_date(string $filter, string $range, array $expected)
    {
        $this->app();

        Discussion::query()->whereKey(2)->update(['created_at' => '1985-05-21 00:00:00']);
        Discussion::query()->whereKey(3)->update(['created_at' => '1995-05-21 23:59:59']);

        $response = $this->send(
            $this->request('GET', '/api/discussions')
                ->withQueryParams(['filter' => [$filter => $range]])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        $this->assertEqualsCanonicalizing($expected, Arr::pluck($data, 'id'));
    }

    #[Test]
    public function hidden_filter_works()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 1])
            ->withQueryParams([
                'filter' => ['hidden' => ''],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEquals(['4'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function hidden_filter_works_negated()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 1])
            ->withQueryParams([
                'filter' => ['-hidden' => ''],
                'include' => 'mostRelevantPost',
            ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEqualsCanonicalizing(['1', '2', '3'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function unread_filter_works()
    {
        $this->app();
        $this->read();

        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 2])
                ->withQueryParams([
                    'filter' => ['unread' => ''],
                    'include' => 'mostRelevantPost',
                ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEquals(['3'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function unread_filter_works_when_negated()
    {
        $this->app();
        $this->read();

        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 2])
                ->withQueryParams([
                    'filter' => ['-unread' => ''],
                    'include' => 'mostRelevantPost',
                ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEqualsCanonicalizing(['1', '2'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function id_filter_works()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
                ->withQueryParams([
                    'filter' => ['id' => '1,3'],
                ])
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $data = json_decode($body, true)['data'];

        // Order-independent comparison
        $this->assertEqualsCanonicalizing(['1', '3'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function id_filter_works_negated()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
                ->withQueryParams([
                    'filter' => ['-id' => '1'],
                ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        // Order-independent comparison
        $this->assertEqualsCanonicalizing(['2', '3'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function id_filter_does_not_reveal_discussions_the_actor_cannot_see()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
                ->withQueryParams([
                    'filter' => ['id' => '2,4'],
                ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        $this->assertEquals(['2'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    public function id_filter_combines_with_other_filters()
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
                ->withQueryParams([
                    'filter' => ['id' => '1,2', 'author' => 'normal'],
                ])
        );

        $data = json_decode($response->getBody()->getContents(), true)['data'];

        $this->assertEquals(['2'], Arr::pluck($data, 'id'), 'IDs do not match');
    }

    #[Test]
    #[DataProvider('pageNumbers')]
    public function page_number_selects_the_page(string $number)
    {
        $response = $this->send(
            $this->request('GET', '/api/discussions')
                ->withQueryParams([
                    'sort' => 'createdAt',
                    'page' => ['number' => $number, 'limit' => '1'],
                ])
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);
        $this->assertEquals(['2'], Arr::pluck(json_decode($body, true)['data'], 'id'));
    }

    public static function pageNumbers(): array
    {
        return [
            'plain' => ['2'],
            'leading zero' => ['02'],
        ];
    }
}
