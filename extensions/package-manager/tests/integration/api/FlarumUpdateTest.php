<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\integration\api;

use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Testing\FakeHttp;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Flarum\Testing\integration\TestCase;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;

/**
 * Updating Flarum from the admin page when the newer one refuses an installed
 * extension: here Flarum 2.1.2, which refuses Tags before 2.1.2.
 */
class FlarumUpdateTest extends TestCase
{
    /** @var list<string> */
    protected array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-extension-manager');
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            is_dir($path) ? (new Filesystem)->deleteDirectory($path) : @unlink($path);
        }

        parent::tearDown();
    }

    #[Test]
    public function the_preflight_says_what_happens_to_an_extension_the_newer_flarum_refuses(): void
    {
        $this->forum(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1']);

        $preflight = $this->preflight('v2.1.2');

        $this->assertSame([], $preflight['pending'], 'the update check has answered already');
        $this->assertSame(['flarum/tags' => 'needs-update', 'flarum/flags' => 'ready'], array_column($preflight['verdicts'], 'state', 'package'));
        $this->assertSame('v2.1.2', $preflight['verdicts'][0]['to']);
    }

    /** What the update check saved is about the release it found, and says nothing about another. */
    #[Test]
    public function the_preflight_of_another_release_ignores_what_the_newest_refuses(): void
    {
        $this->forum(['flarum/core' => '^2.1', 'flarum/tags' => 'v2.1.1']);

        $this->assertSame(['ready', 'ready'], array_column($this->preflight('2.1.3')['verdicts'], 'state'));
    }

    #[Test]
    public function the_preflight_names_the_exact_version_that_holds_a_refused_extension(): void
    {
        $this->forum(['flarum/core' => '^2.1', 'flarum/tags' => 'v2.1.1']);

        $preflight = $this->preflight('v2.1.2');

        $this->assertSame(1, $preflight['blocked']);
        $this->assertSame(['flarum/tags', 'blocked', 'v2.1.1'], [$preflight['verdicts'][0]['package'], $preflight['verdicts'][0]['state'], $preflight['verdicts'][0]['pinned']]);
    }

    #[Test]
    public function updating_flarum_alone_takes_along_what_it_refuses(): void
    {
        $this->forum(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1']);

        $this->assertSame(['flarum/core', 'flarum/tags'], $this->start(['packages' => ['flarum/core']])->requested());
    }

    /** The branch is not the release the update check found. */
    #[Test]
    public function the_nightly_build_takes_along_nothing_the_newest_release_refuses(): void
    {
        $this->forum(['flarum/core' => '^2.1', 'flarum/flags' => '^2.1', 'acme/tags' => '^2.1'], refused: 'acme/tags');
        $this->app()->getContainer()->instance('flarum-extension-manager.http', FakeHttp::client(
            fn (string $url): ?string => preg_match('#/p2/(flarum/\w+)~dev\.json$#', $url, $m) ? (string) json_encode(['packages' => [$m[1] => [['version' => '2.x-dev']]]]) : null
        ));

        $work = $this->start(['packages' => ['flarum/core'], 'nightly' => true]);

        $this->assertSame(['flarum/core', 'flarum/flags'], $work->requested());
        $this->assertSame(['flarum/core' => '2.x-dev', 'flarum/flags' => '2.x-dev'], $work->repin());
    }

    /** @param array<string,string> $require */
    protected function forum(array $require, string $refused = 'flarum/tags'): void
    {
        $base = $this->paths()->base;

        $this->write($base.'/composer.json', ['require' => $require]);
        $this->write($base.'/composer.lock', ['packages' => array_map(
            fn (string $name, string $type): array => ['name' => $name, 'type' => $type, 'version' => 'v2.1.1', 'require' => ['flarum/core' => '^2.1.1']],
            ['flarum/core', $refused, 'flarum/flags'],
            ['library', 'flarum-extension', 'flarum-extension']
        )]);
        $this->write($this->paths()->storage.'/extension-manager/updates.json', ['checkedAt' => time(), 'updates' => [
            'flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2', 'conflict' => [$refused => '<2.1.2'], 'along' => [$refused => 'v2.1.2']],
        ]]);
    }

    /** @return array<string,mixed> */
    protected function preflight(string $target): array
    {
        $response = $this->send($this->request('GET', '/api/extension-manager/core', ['authenticatedAs' => 1])->withQueryParams(['target' => $target]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['preflight'];
    }

    /**
     * @param array<string,mixed> $body
     * @return WorkDir the folder of the run it started
     */
    protected function start(array $body): WorkDir
    {
        $container = $this->app()->getContainer();
        $this->written[] = $container->make(RunStore::class)->dir();

        $response = $this->send($this->request('POST', '/api/extension-manager/update', ['authenticatedAs' => 1, 'json' => $body]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return new WorkDir($container->make(TranslatorInterface::class), $this->paths()->storage, json_decode((string) $response->getBody(), true)['run']['id']);
    }

    protected function paths(): Paths
    {
        return $this->app()->getContainer()->make(Paths::class);
    }

    /** @param array<string,mixed> $contents */
    protected function write(string $path, array $contents): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($path));
        file_put_contents($path, json_encode($contents));
        $this->written[] = $path;
    }
}
