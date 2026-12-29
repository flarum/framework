<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Flarum\Database\Eloquent\Collection;
use Flarum\Extend;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\SearchCriteria;
use Flarum\Search\SearchManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Search\UserSearcher;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use PHPUnit\Framework\Attributes\Test;

/**
 * Searching members matches part of a name, not only its start, so someone
 * can be found from whatever part of their name is remembered.
 */
class SearchTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                ['id' => 2, 'username' => 'normal', 'email' => 'normal@machine.local', 'is_email_confirmed' => 1],
                ['id' => 3, 'username' => 'malice', 'email' => 'malice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'Alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
            ],
        ]);
    }

    #[Test]
    public function matches_part_of_a_username(): void
    {
        $this->assertEqualsCanonicalizing(['malice', 'Alice'], $this->search('lic'));
    }

    #[Test]
    public function usernames_starting_with_the_text_come_first(): void
    {
        $this->assertSame(['Alice', 'malice', 'normal'], $this->search('al'));
    }

    #[Test]
    public function an_explicit_sort_still_applies(): void
    {
        $this->assertSame(['normal', 'malice', 'Alice'], $this->search('al', ['sort' => '-username']));
    }

    #[Test]
    public function pages_keep_the_order_of_the_whole_list(): void
    {
        $this->assertSame(['Alice', 'malice'], $this->search('al', ['page' => ['limit' => 2]]));
        $this->assertSame(['malice', 'normal'], $this->search('al', ['page' => ['limit' => 2, 'offset' => 1]]));
        $this->assertSame([], $this->search('nobody'));
    }

    #[Test]
    public function reads_the_full_rows_of_only_the_users_on_the_page(): void
    {
        $queries = $this->userQueries(['q' => 'al'], 1);

        $this->assertCount(2, $queries);
        $this->assertStringContainsString('like', $queries[0]);
        $this->assertStringNotContainsString('*', $queries[0]);
        $this->assertStringNotContainsString(' in (select ', $queries[0]);
        $this->assertStringNotContainsString('like', $queries[1]);
        $this->assertStringContainsString('in (4, 3)', $queries[1], 'The page of one, and one more to tell whether others follow.');
    }

    #[Test]
    public function an_explicit_sort_cannot_be_read_from_its_index(): void
    {
        $queries = $this->userQueries(['q' => 'al'], 10, ['commentCount' => 'desc']);

        $this->assertMatchesRegularExpression('/order by coalesce\(.comment_count., null\) desc, .\w*users.\..id. desc/', $queries[0]);
    }

    #[Test]
    public function takes_one_query_without_a_text_or_a_match(): void
    {
        $this->assertCount(1, $this->userQueries(['q' => '']));
        $this->assertCount(1, $this->userQueries(['q' => 'nobody']));
    }

    #[Test]
    public function keeps_columns_an_extension_selects(): void
    {
        $this->mutateSearch(fn (Builder $query) => $query->selectRaw('id * 2 as doubled'));

        $this->assertEquals(['Alice' => 8, 'malice' => 6], $this->results(['q' => 'lic'])->pluck('doubled', 'username')->all());
    }

    #[Test]
    public function keeps_rows_an_extension_takes_from_elsewhere(): void
    {
        $this->mutateSearch(fn (Builder $query) => $query->fromSub(
            User::query()->select('users.*')->selectRaw('id * 2 as doubled'),
            'users'
        ));

        $this->assertEquals(['Alice' => 8, 'malice' => 6], $this->results(['q' => 'lic'])->pluck('doubled', 'username')->all());
    }

    #[Test]
    public function an_explicit_sort_applies_to_users_an_extension_joins(): void
    {
        $this->mutateSearch(fn (Builder $query) => $query->leftJoin('users as other', 'other.id', '=', 'users.id'));

        $this->assertSame(['normal', 'malice', 'Alice'], $this->search('al', ['sort' => '-username']));
    }

    #[Test]
    public function keeps_what_an_extension_does_with_the_results(): void
    {
        $this->mutateSearch(fn (Builder $query) => $query
            ->with('groups')
            ->afterQuery(fn (Collection $users) => $users->reject(fn (User $user) => $user->username === 'malice')));

        $results = $this->results(['q' => 'lic']);

        $this->assertInstanceOf(Collection::class, $results);
        $this->assertSame(['Alice'], $results->pluck('username')->all());
        $this->assertTrue($results->first()->relationLoaded('groups'));
    }

    private function mutateSearch(callable $mutate): void
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addMutator(UserSearcher::class, function (DatabaseSearchState $state) use ($mutate): void {
                    $mutate($state->getQuery());
                })
        );
    }

    private function results(array $filters): EloquentCollection
    {
        return $this->app()->getContainer()->make(SearchManager::class)
            ->query(User::class, new SearchCriteria(User::findOrFail(1), $filters, 10, sortIsDefault: true))
            ->getResults();
    }

    /**
     * @return string[]
     */
    private function userQueries(array $filters, int $limit = 10, ?array $sort = null): array
    {
        $this->app();
        $actor = User::findOrFail(1);
        $actor->getPermissions();
        $search = $this->app()->getContainer()->make(SearchManager::class);

        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $search->query(User::class, new SearchCriteria($actor, $filters, $limit, sort: $sort, sortIsDefault: $sort === null));

        $db->disableQueryLog();

        return array_map(strtolower(...), array_column($db->getQueryLog(), 'query'));
    }

    /**
     * @return string[]
     */
    private function search(string $q, array $params = []): array
    {
        $response = $this->send(
            $this->request('GET', '/api/users', ['authenticatedAs' => 1])
                ->withQueryParams(['filter' => ['q' => $q]] + $params)
        );

        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return array_map(fn (array $user) => $user['attributes']['username'], json_decode($body, true)['data']);
    }
}
