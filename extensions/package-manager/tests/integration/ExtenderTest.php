<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\integration;

use Composer\InstalledVersions;
use Flarum\Extension\AbandonedExtensionsFetcher;
use Flarum\ExtensionManager\Api\Controller\CoreController;
use Flarum\ExtensionManager\Console\AfterUpdateCommand;
use Flarum\ExtensionManager\Discover\Packagist;
use Flarum\ExtensionManager\Extend\ExtensionManager;
use Flarum\ExtensionManager\Host\HostCheck;
use Flarum\ExtensionManager\Host\HostCheckResult;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepsFactory;
use Flarum\ExtensionManager\Testing\FakeHttp;
use Flarum\ExtensionManager\Work\UpdateCheck;
use Flarum\Foundation\Paths;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ExtenderTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private ?string $composerJson = null;
    private ?string $composerJsonBefore = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-extension-manager');
        $this->prepareDatabase(['users' => [$this->normalUser()]]);
    }

    protected function tearDown(): void
    {
        if ($this->composerJson !== null) {
            $this->composerJsonBefore === null ? unlink($this->composerJson) : file_put_contents($this->composerJson, $this->composerJsonBefore);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_host_check_is_a_row_after_the_hosts_own(): void
    {
        $this->extend((new ExtensionManager())->hostCheck('acme-backups', OldBackup::class));

        $checks = $this->json($this->send($this->request('GET', '/api/extension-manager/state', ['authenticatedAs' => 1])))['host']['checks'];

        $this->assertSame('memory', $checks[0]['id']);
        $this->assertSame(['id' => 'acme-backups', 'ok' => true, 'warn' => true, 'what' => 'Backup: 9 days old', 'why' => 'Make a new one first.'], end($checks));
    }

    /** The admin page reads the state while the host keeps cutting its steps off, and a check can be slow. */
    #[Test]
    public function the_host_is_not_checked_for_a_reader_that_does_not_want_it(): void
    {
        $this->extend((new ExtensionManager())->hostCheck('acme-backups', OldBackup::class));
        OldBackup::$checked = 0;

        $state = $this->json($this->send($this->request('GET', '/api/extension-manager/state', ['authenticatedAs' => 1])->withQueryParams(['host' => '0'])));

        $this->assertArrayHasKey('run', $state);
        $this->assertArrayNotHasKey('host', $state);
        $this->assertSame(0, OldBackup::$checked);
    }

    #[Test]
    public function a_replaced_update_check_is_the_one_every_screen_reads(): void
    {
        $this->app()->getContainer()->bind(UpdateCheck::class, fn (): UpdateCheck => new OneUpdate());

        $core = $this->app()->getContainer()->make(CoreController::class);

        $this->assertSame(['to' => '9.9.9'], (new ReflectionMethod($core, 'newestCore'))->invoke($core));
        $this->assertSame('9.9.9', $this->json($this->send($this->request('GET', '/api/extension-manager/state', ['authenticatedAs' => 1])))['updates']['available']['flarum/core']['to']);
    }

    #[Test]
    public function a_host_check_can_refuse_to_start_anything(): void
    {
        $this->extend((new ExtensionManager())->hostCheck('acme-managed', ManagedForum::class));

        $host = $this->json($this->send($this->request('GET', '/api/extension-manager/state', ['authenticatedAs' => 1])))['host'];

        $this->assertFalse(end($host['checks'])['ok']);
        $this->assertSame('Nothing can be installed, updated or removed at the moment. Acme Hosting updates this forum.', $host['summary']);
        $this->assertNull($host['summaryKey']);

        // A removal is refused before that when the forum doesn't require the package.
        $this->composerJson = $this->composerJson();
        $this->composerJsonBefore = is_file($this->composerJson) ? (string) file_get_contents($this->composerJson) : null;
        file_put_contents($this->composerJson, '{"require":{"acme/widget":"^1.0"}}');

        foreach (['update', 'install', 'remove'] as $mode) {
            $response = $this->start(['packages' => ['acme/widget'], 'mode' => $mode]);
            $error = $this->json($response)['errors'][0];

            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame('host_check_refused', $error['code']);
            $this->assertSame('Acme Hosting updates this forum.', $error['detail']);
        }

        $this->assertNull($this->app()->getContainer()->make(RunStore::class)->latest());
    }

    #[Test]
    public function a_host_check_that_breaks_refuses_nothing(): void
    {
        $this->extend(
            (new ExtensionManager())->hostCheck('acme-broken', BrokenCheck::class)->hostCheck('acme-gone', 'Acme\\No\\Such\\Check')
        );

        $checks = array_column($this->json($this->send($this->request('GET', '/api/extension-manager/state', ['authenticatedAs' => 1])))['host']['checks'], null, 'id');

        $this->assertTrue($checks['acme-broken']['warn']);
        $this->assertSame('the backup server is away ?', $checks['acme-broken']['why']);
        $this->assertTrue($checks['acme-gone']['warn']);
        $this->assertNull($this->app()->getContainer()->make(\Flarum\ExtensionManager\Host\HostChecks::class)->refusal());
    }

    #[Test]
    public function commands_run_once_the_new_code_is_live_and_before_the_forum_is_checked(): void
    {
        $this->extend(
            (new ExtensionManager())->afterUpdate('acme:purge')->afterUpdate('acme:warm'),
            (new ExtensionManager())->afterUpdate('acme:purge')
        );

        $items = $this->app()->getContainer()->make(StepsFactory::class)->for('r-extender-test')->itemsFor('finalise', Run::start('r-extender-test', time()));
        $command = $this->app()->getContainer()->make(AfterUpdateCommand::class);
        $command->run(new ArrayInput([]), $output = new BufferedOutput());

        $this->assertSame(['code cache', 'other extensions', 'check the site again', 'tidy the trash'], array_slice($items, -4));
        $this->assertSame(['acme:purge', 'acme:warm'], json_decode(substr(trim($output->fetch()), strlen(AfterUpdateCommand::ANSWER)), true));
    }

    #[Test]
    public function a_category_reaches_the_search_next_to_the_built_in_ones(): void
    {
        $this->extend((new ExtensionManager())->category('acme-chat', 'chat', ['realtime']));
        $container = $this->app()->getContainer();

        $this->assertSame(['q' => 'chat', 'tags' => ['realtime']], $container->make('flarum-extension-manager.categories')['acme-chat']);
        $this->assertSame(Packagist::CATEGORIES, array_diff_key($container->make('flarum-extension-manager.categories'), ['acme-chat' => 0]));
    }

    #[Test]
    public function a_library_category_recognizes_real_runtime_packages(): void
    {
        $this->extend((new ExtensionManager())->category('acme-libraries', type: 'flarum-library'));
        $container = $this->app()->getContainer();
        $categories = $container->make('flarum-extension-manager.categories');

        $this->assertSame(['type' => 'flarum-library'], $categories['acme-libraries']);

        $results = [['name' => 'acme/library'], ['name' => 'acme/dev'], ['name' => 'acme/replaced'], ['name' => 'acme/missing']];
        $container->bind(Packagist::class, fn (): Packagist => new OneExtension($results, $categories));

        $original = InstalledVersions::getAllRawData()[0];
        $fixture = $original;
        $fixture['versions']['acme/library'] = ['type' => 'library', 'version' => '1.0.0.0', 'dev_requirement' => false];
        $fixture['versions']['acme/dev'] = ['type' => 'flarum-library', 'version' => '1.0.0.0', 'dev_requirement' => true];
        $fixture['versions']['acme/replaced'] = ['replaced' => ['1.0.0'], 'dev_requirement' => false];
        InstalledVersions::reload($fixture);

        try {
            $response = $this->send(
                $this->request('GET', '/api/extension-manager/discover', ['authenticatedAs' => 1])
                    ->withQueryParams(['category' => 'acme-libraries'])
            );
        } finally {
            InstalledVersions::reload($original);
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['acme/library' => true, 'acme/dev' => false, 'acme/replaced' => false, 'acme/missing' => false],
            array_column($this->json($response)['results'], 'installed', 'name')
        );
    }

    #[Test]
    public function the_catalogue_can_be_replaced_and_is_only_built_for_an_admin(): void
    {
        $built = 0;
        $this->app()->getContainer()->bind(Packagist::class, function () use (&$built): Packagist {
            $built++;

            return new OneExtension();
        });

        $this->assertContains($this->send($this->request('GET', '/api/extension-manager/discover'))->getStatusCode(), [401, 403]);
        $this->assertSame(403, $this->send($this->request('GET', '/api/extension-manager/discover', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame(0, $built, 'building it can fetch the abandoned list');

        $found = $this->json($this->send($this->request('GET', '/api/extension-manager/discover', ['authenticatedAs' => 1])));

        $this->assertSame(['acme/only'], array_column($found['results'], 'name'));
    }

    #[Test]
    public function show_more_reaches_the_source_of_the_first_page(): void
    {
        $asked = [];
        $container = $this->app()->getContainer();
        $container->instance(AbandonedExtensionsFetcher::class, $this->createStub(AbandonedExtensionsFetcher::class));
        $container->instance('flarum-extension-manager.http', FakeHttp::client(function (string $url) use (&$asked): string {
            $asked[] = parse_url($url, PHP_URL_HOST);

            return (string) json_encode(['results' => [['name' => 'acme/foo']], 'data' => [['package' => 'acme/foo']], 'meta' => []]);
        }));

        foreach (['flarum.org', 'packagist', ['x']] as $source) {
            $response = $this->send(
                $this->request('GET', '/api/extension-manager/discover', ['authenticatedAs' => 1])->withQueryParams(['q' => 'foo', 'page' => '2', 'source' => $source])
            );

            $this->assertSame(200, $response->getStatusCode());
        }

        $this->assertSame(['flarum.org', 'packagist.org', 'packagist.org'], $asked);
    }

    /** @param array<string,mixed> $body */
    private function start(array $body): ResponseInterface
    {
        $this->app()->getContainer()->bind(Packagist::class, fn (): Packagist => new OneExtension());

        return $this->send($this->request('POST', '/api/extension-manager/update', ['authenticatedAs' => 1, 'json' => $body]));
    }

    private function composerJson(): string
    {
        return $this->app()->getContainer()->make(Paths::class)->base.'/composer.json';
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }
}

class OldBackup implements HostCheck
{
    public static int $checked = 0;

    public function check(): HostCheckResult
    {
        self::$checked++;

        return HostCheckResult::warning('Backup: 9 days old', 'Make a new one first.');
    }
}

class ManagedForum implements HostCheck
{
    public function check(): HostCheckResult
    {
        return HostCheckResult::refuse('Managed by Acme Hosting', 'Acme Hosting updates this forum.');
    }
}

class BrokenCheck implements HostCheck
{
    public function check(): HostCheckResult
    {
        throw new RuntimeException("the backup server is away \xff");
    }
}

class OneUpdate extends UpdateCheck
{
    public function __construct()
    {
    }

    public function current(string $lockPath): array
    {
        return ['updates' => ['flarum/core' => ['to' => '9.9.9']]];
    }

    public function isStale(): bool
    {
        return false;
    }
}

/** A catalogue of its own, with no Packagist behind it. */
class OneExtension extends Packagist
{
    public function __construct(
        protected array $results = [['name' => 'acme/only']],
        array $categories = Packagist::CATEGORIES
    ) {
        $this->categories = $categories;
    }

    public function search(string $query, int $perPage = 12, int $page = 1, string $category = ''): array
    {
        return ['results' => $this->results, 'total' => count($this->results), 'error' => null, 'more' => false, 'page' => 1];
    }

    public function refuseReplaced(array $names, \Flarum\ExtensionManager\Discover\Compatibility $compat): void
    {
    }
}
