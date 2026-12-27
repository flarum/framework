<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\search;

use Flarum\Extend;
use Flarum\Search\AbstractDriver;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Search\SearchManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Search\UserSearcher;
use Flarum\User\User;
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

    private function describe(int $actorId = 1, string $model = User::class): array
    {
        return $this->app()->getContainer()->make(SearchManager::class)->describeSearch($model, User::findOrFail($actorId));
    }

    public static function booleanForAdmins(User $actor): ?array
    {
        return $actor->isAdmin() ? ['kind' => 'boolean'] : null;
    }

    #[Test]
    public function a_model_without_a_searcher_has_neither_search_nor_filters()
    {
        $this->assertSame(['fulltext' => false, 'filters' => []], $this->describe(model: stdClass::class));
    }

    #[Test]
    public function a_model_searched_by_another_driver_has_search_but_no_filters()
    {
        $this->extend((new Extend\SearchDriver(ExternalSearchDriver::class))->addSearcher(User::class, UserSearcher::class));
        $this->setting('search_driver_'.User::class, ExternalSearchDriver::name());

        $this->assertSame(['fulltext' => true, 'filters' => []], $this->describe());
    }

    #[Test]
    public function an_extender_replaces_the_description_of_a_registered_filter()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->describeFilter(UserSearcher::class, 'email', ['kind' => 'string', 'label' => 'Address'])
                ->describeFilter(UserSearcher::class, 'notRegistered', ['kind' => 'string'])
        );

        $filters = $this->describe()['filters'];

        $this->assertSame(['kind' => 'string', 'label' => 'Address'], $filters['email']);
        $this->assertArrayNotHasKey('notRegistered', $filters);
    }

    #[Test]
    public function a_callable_description_can_hide_the_filter_from_an_actor()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->describeFilter(UserSearcher::class, 'bounced', self::booleanForAdmins(...))
                ->describeFilter(UserSearcher::class, 'group', [self::class, 'booleanForAdmins'])
        );

        $admin = $this->describe()['filters'];
        $member = $this->describe(2)['filters'];

        foreach (['bounced', 'group'] as $key) {
            $this->assertSame(['kind' => 'boolean'], $admin[$key]);
            $this->assertArrayNotHasKey($key, $member);
        }
    }
}

class ExternalSearchDriver extends AbstractDriver
{
    public static function name(): string
    {
        return 'external';
    }
}
