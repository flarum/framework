<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Testing\Tests\integration;

use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Config;
use Flarum\Locale\Translator;
use Flarum\Post\Post;
use Flarum\Settings\DefaultSettingsRepository;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Builder;
use Laminas\Diactoros\Response\EmptyResponse;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class TestCaseTest extends TestCase
{
    #[Test]
    public function admin_user_created_as_part_of_default_state()
    {
        $this->app();

        $this->assertEquals(1, User::query()->count());

        $user = User::find(1);

        $this->assertEquals('admin', $user->username);
        $this->assertEquals('admin@machine.local', $user->email);
        $this->assertTrue($user->isAdmin());
    }

    #[Test]
    public function can_add_settings_via_method()
    {
        $this->setting('hello', 'world');
        $this->setting('display_name_driver', 'something_other_than_username');

        $settings = $this->app()->getContainer()->make(SettingsRepositoryInterface::class);

        $this->assertEquals('world', $settings->get('hello'));
        $this->assertEquals('something_other_than_username', $settings->get('display_name_driver'));
    }

    #[Test]
    public function settings_cleaned_up_from_previous_method()
    {
        $settings = $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
        $defaults = $this->app()->getContainer()->make(DefaultSettingsRepository::class);

        $this->assertEquals(null, $settings->get('hello'));
        $this->assertEquals($defaults->get('display_name_driver'), $settings->get('display_name_driver'));
    }

    #[Test]
    public function can_add_config_via_method()
    {
        $this->config('hello', 'world');
        $this->config('url', 'https://flarum.org');
        $this->config('level1.level2', 'value');

        $config = $this->app()->getContainer()->make(Config::class);

        $this->assertEquals('world', $config['hello']);
        $this->assertEquals('https://flarum.org', $config['url']);
        $this->assertEquals('value', $config['level1']['level2']);
    }

    #[Test]
    public function config_cleaned_up_from_previous_method()
    {
        $config = $this->app()->getContainer()->make(Config::class);

        $this->assertEquals(null, $config['hello']);
        $this->assertEquals('http://localhost', $config['url']);
        $this->assertFalse(isset($config['level1']['level2']));
    }

    #[Test]
    public function current_extension_not_applied_by_default()
    {
        $response = $this->send(
            $this->request('GET', '/')
        );

        $this->assertStringNotContainsString('notARealSetting', $response->getBody()->getContents());
    }

    #[Test]
    public function current_extension_applied_if_specified()
    {
        $this->extension('flarum-testing-tests');

        $response = $this->send(
            $this->request('GET', '/')
        );

        $this->assertStringContainsString('notARealSetting', $response->getBody()->getContents());
    }

    #[Test]
    public function current_extension_migrations_applied_if_specified()
    {
        $this->extension('flarum-testing-tests');

        $tableExists = $this->app()->getContainer()->make(Builder::class)->hasTable('testing_table');
        $this->assertTrue($tableExists);
    }

    #[Test]
    public function current_extension_considered_enabled_after_boot()
    {
        $this->extension('flarum-testing-tests');

        $enabled = $this->app()->getContainer()->make('flarum.extensions')->isEnabled('flarum-testing-tests');
        $this->assertTrue($enabled);
    }

    #[Test]
    public function extensions_booted_in_dependency_order()
    {
        $this->extension('flarum-mentions', 'flarum-tags');

        $enabled = $this->app()->getContainer()->make('flarum.extensions')->getEnabledExtensions();
        $this->assertEquals(['flarum-tags', 'flarum-mentions'], array_keys($enabled));
    }

    #[Test]
    public function current_extension_locales_applied_if_specified()
    {
        $this->extension('flarum-testing-tests');

        $translator = $this->app()->getContainer()->make(Translator::class);

        $this->assertEquals('Translation from extension', $translator->trans('flarum-testing-tests.test'));
    }

    #[Test]
    public function can_apply_extenders()
    {
        $this->extend(
            (new Extend\Settings)->serializeToForum('notARealSetting', 'not.a.real.setting')
        );

        $response = $this->send(
            $this->request('GET', '/')
        );

        $this->assertStringContainsString('notARealSetting', $response->getBody()->getContents());
    }

    #[Test]
    public function can_apply_route_extenders()
    {
        $this->extend(
            (new Extend\Frontend('forum'))->route('/arbitrary', 'arbitrary')
        );

        $response = $this->send(
            $this->request('GET', '/arbitrary')
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function an_aggregate_loaded_per_record_fails_as_an_n_plus_one()
    {
        $this->prepareDatabase([
            Discussion::class => array_map(fn (int $id): array => ['id' => $id, 'user_id' => 1], range(1, 6)),
        ]);

        $this->extend(
            (new Extend\Routes('api'))->get('/posts-exist-per-discussion', 'posts-exist-per-discussion', PostsExistPerDiscussion::class)
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('ran one query per record');

        // The deliberate N+1 must not reach CI's repeated-query report.
        $logPath = getenv('FLARUM_REPEATED_QUERY_LOG');
        putenv('FLARUM_REPEATED_QUERY_LOG');

        try {
            $this->send(
                $this->request('GET', '/api/posts-exist-per-discussion')
            );
        } finally {
            if ($logPath !== false) {
                putenv("FLARUM_REPEATED_QUERY_LOG=$logPath");
            }
        }
    }

    #[Test]
    public function routes_added_by_current_extension_not_accessible_by_default()
    {
        $response = $this->send(
            $this->request('GET', '/added-by-extension')
        );

        $this->assertEquals(404, $response->getStatusCode());
    }

    #[Test]
    public function routes_added_by_current_extension_accessible()
    {
        $this->extension('flarum-testing-tests');

        $response = $this->send(
            $this->request('GET', '/added-by-extension')
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function extension_url_correct()
    {
        $this->extension('flarum-testing-tests');
        $expected = $this->app()->getContainer()->make('filesystem')->disk('flarum-assets')->url('/flarum-testing-tests/');
        // We need to test this since we override it.
        /** @var ExtensionManager $extensions */
        $extensions = $this->app()->getContainer()->make('flarum.extensions');
        $currExtension = $extensions->getExtension('flarum-testing-tests');
        $baseAssetsUrl = $extensions->getAsset($currExtension, '');

        $this->assertEquals($expected, $baseAssetsUrl);
    }

    #[Test]
    public function on_delete_cascade_runs()
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'user_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1],
            ],
        ]);

        // Through the query builder, as Discussion's deleted hook removes the posts itself.
        $this->database()->table('discussions')->where('id', 1)->delete();

        $this->assertNull($this->database()->table('posts')->find(1));
    }

    #[Test]
    public function on_delete_set_null_runs()
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'user_id' => 1, 'first_post_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1],
            ],
        ]);

        $this->database()->table('posts')->where('id', 1)->delete();

        $this->assertNull($this->database()->table('discussions')->find(1)->first_post_id);
    }

    #[Test]
    public function fixtures_can_reference_rows_inserted_after_them()
    {
        $this->prepareDatabase([
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'user_id' => 1],
            ],
        ]);

        $this->assertEquals(1, $this->database()->table('posts')->find(1)->discussion_id);
    }

    #[Test]
    public function fixtures_seeded_in_a_new_transaction_can_reference_rows_inserted_after_them()
    {
        $this->prepareDatabase([
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'user_id' => 1],
            ],
        ]);

        // As a test that inserts rows outside the per-test transaction does.
        $this->database()->rollBack();
        $this->database()->beginTransaction();
        $this->populateDatabase();

        $this->assertEquals(1, $this->database()->table('posts')->find(1)->discussion_id);
    }

    #[Test]
    public function a_reference_to_a_missing_row_is_rejected_after_seeding()
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'user_id' => 1],
            ],
        ]);

        // Seeds the fixtures, which must not be what throws.
        $this->app();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/foreign key constraint/i');

        // MySQL 9.7 skips the check when any column of the index behind the key is null, here (discussion_id, number).
        $this->database()->table('posts')->insert(
            $this->throughFactory(Post::class, ['id' => 1, 'discussion_id' => 2, 'number' => 1, 'user_id' => 1])
        );
    }
}

class PostsExistPerDiscussion implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        foreach (Discussion::all() as $discussion) {
            $discussion->loadExists('posts');
        }

        return new EmptyResponse();
    }
}
