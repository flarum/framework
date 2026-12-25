<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\search;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Search\DiscussionSearcher;
use Flarum\Extend;
use Flarum\Search\AbstractDriver;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchManager;
use Flarum\Search\SearchState;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Search\UserSearcher;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

class SearchManagerMetadataTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    private function manager(): SearchManager
    {
        return $this->app()->getContainer()->make(SearchManager::class);
    }

    private function describedFilters(User $actor): array
    {
        return $this->manager()->describeSearch(User::class, $actor)['filters'];
    }

    private function admin(): User
    {
        $this->app();

        return User::findOrFail(1);
    }

    private function member(): User
    {
        $this->app();

        return User::findOrFail(2);
    }

    #[Test]
    public function search_is_empty_for_non_searchable_resources()
    {
        $this->assertSame(['fulltext' => false, 'filters' => []], $this->manager()->describeSearch(stdClass::class, $this->admin()));
    }

    #[Test]
    public function described_filters_are_scoped_to_the_actor()
    {
        $admin = $this->describedFilters($this->admin());
        $member = $this->describedFilters($this->member());

        $this->assertArrayHasKey('email', $admin);
        $this->assertArrayNotHasKey('email', $member);
        $this->assertArrayHasKey('group', $member);
    }

    #[Test]
    public function a_callable_extender_description_receives_the_actor()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addFilter(UserSearcher::class, CustomMetadataFilter::class)
                ->describeFilter(UserSearcher::class, 'customMetadata', fn (User $actor) => $actor->isAdmin() ? ['kind' => 'boolean'] : null)
        );

        $this->assertSame(['kind' => 'boolean'], $this->describedFilters($this->admin())['customMetadata']);
        $this->assertArrayNotHasKey('customMetadata', $this->describedFilters($this->member()));
    }

    #[Test]
    #[DataProvider('methodCallables')]
    public function a_method_callable_extender_description_receives_the_actor(callable $description)
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addFilter(UserSearcher::class, CustomMetadataFilter::class)
                ->describeFilter(UserSearcher::class, 'customMetadata', $description)
        );

        $this->assertSame(['kind' => 'boolean'], $this->describedFilters($this->admin())['customMetadata']);
        $this->assertArrayNotHasKey('customMetadata', $this->describedFilters($this->member()));
    }

    public static function methodCallables(): array
    {
        return [
            'instance method' => [[new CustomMetadataDescription(), 'describe']],
            'static method' => [[CustomMetadataDescription::class, 'describeStatically']],
        ];
    }

    #[Test]
    public function a_resource_searched_by_another_driver_is_described_with_its_fulltext_and_no_filters()
    {
        $this->extend((new Extend\SearchDriver(ExternalSearchDriver::class))->addSearcher(User::class, UserSearcher::class));
        $this->setting('search_driver_'.User::class, ExternalSearchDriver::name());

        $this->assertTrue($this->manager()->searchable(User::class));
        $this->assertSame(['fulltext' => true, 'filters' => []], $this->manager()->describeSearch(User::class, $this->admin()));
    }

    #[Test]
    public function a_resource_another_driver_does_not_support_has_no_fulltext()
    {
        $this->extend((new Extend\SearchDriver(ExternalSearchDriver::class))->addSearcher(Discussion::class, DiscussionSearcher::class));
        $this->setting('search_driver_'.User::class, ExternalSearchDriver::name());

        $this->assertSame(['fulltext' => false, 'filters' => []], $this->manager()->describeSearch(User::class, $this->admin()));
    }

    #[Test]
    public function users_support_fulltext()
    {
        $this->assertTrue($this->manager()->describeSearch(User::class, $this->admin())['fulltext']);
    }

    #[Test]
    public function filters_describe_through_the_interface()
    {
        $described = $this->describedFilters($this->admin());

        $this->assertSame(['kind' => 'string', 'negatable' => true], $described['email']);
        $this->assertSame(['kind' => 'relationship', 'related' => 'groups', 'negatable' => true], $described['group']);
    }

    #[Test]
    public function filters_without_a_description_are_left_out()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addFilter(UserSearcher::class, CustomMetadataFilter::class)
        );

        $this->assertArrayNotHasKey('customMetadata', $this->describedFilters($this->admin()));
    }

    #[Test]
    public function an_extender_can_describe_a_filter_it_does_not_own()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addFilter(UserSearcher::class, CustomMetadataFilter::class)
                ->describeFilter(UserSearcher::class, 'customMetadata', ['kind' => 'boolean'])
        );

        $this->assertSame(['kind' => 'boolean'], $this->describedFilters($this->admin())['customMetadata']);
    }

    #[Test]
    public function a_filter_with_an_empty_extender_description_is_still_listed()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addFilter(UserSearcher::class, CustomMetadataFilter::class)
                ->describeFilter(UserSearcher::class, 'customMetadata', [])
        );

        $this->assertArrayHasKey('customMetadata', $this->describedFilters($this->admin()));
    }

    #[Test]
    public function an_extender_description_wins_over_the_interface()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->describeFilter(UserSearcher::class, 'email', fn () => ['kind' => 'string', 'format' => 'email'])
        );

        $this->assertSame(
            ['kind' => 'string', 'format' => 'email'],
            $this->describedFilters($this->admin())['email']
        );
    }

    #[Test]
    public function a_description_for_an_unregistered_key_is_ignored()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->describeFilter(UserSearcher::class, 'nope', ['kind' => 'string'])
        );

        $this->assertArrayNotHasKey('nope', $this->describedFilters($this->admin()));
    }
}

class CustomMetadataFilter implements FilterInterface
{
    public function getFilterKey(): string
    {
        return 'customMetadata';
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
    }
}

class CustomMetadataDescription
{
    public function describe(User $actor): ?array
    {
        return self::describeStatically($actor);
    }

    public static function describeStatically(User $actor): ?array
    {
        return $actor->isAdmin() ? ['kind' => 'boolean'] : null;
    }
}

class ExternalSearchDriver extends AbstractDriver
{
    public static function name(): string
    {
        return 'external';
    }
}
