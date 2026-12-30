<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\integration\api;

use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Testing\FakeHttp;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Locale\TranslatorInterface;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Updating Flarum from the admin page when the newer one refuses an installed
 * extension: here Flarum 2.1.2, which refuses Tags before 2.1.2.
 */
class FlarumUpdateTest extends TestCase
{
    use WritesForumFiles;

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

        $preflight = $this->preflight('2.1.3');

        $this->assertSame(['ready', 'ready'], array_column($preflight['verdicts'], 'state'));
        $this->assertFalse($preflight['repin']);
    }

    /** Only an exact version in `require` is one that --repin raises. */
    #[Test]
    #[TestWith(['v2.1.1', 'require', true])]
    #[TestWith(['=2.1.1', 'require', true])]
    #[TestWith(['>=2.1.0 <2.1.2', 'require', false])]
    #[TestWith(['v2.1.1', 'require-dev', false])]
    // Could not be asked about, so there is nothing to raise it to.
    #[TestWith(['v2.1.1', 'require', false, []])]
    public function the_preflight_names_the_requirement_that_holds_a_refused_extension(string $requirement, string $section, bool $repin, array $along = ['flarum/tags' => 'v2.1.2']): void
    {
        $this->forum([], along: $along);
        $this->write($this->paths()->base.'/composer.json', [$section => ['flarum/tags' => $requirement]]);

        $preflight = $this->preflight('v2.1.2');

        $this->assertSame([1, $repin], [$preflight['blocked'], $preflight['repin']]);
        $this->assertSame(['flarum/tags', 'blocked', $requirement], [$preflight['verdicts'][0]['package'], $preflight['verdicts'][0]['state'], $preflight['verdicts'][0]['held']]);
    }

    #[Test]
    public function updating_flarum_alone_takes_along_what_it_refuses(): void
    {
        $this->forum(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1']);

        $this->assertSame(['flarum/core', 'flarum/tags'], $this->start(['packages' => ['flarum/core']])->requested());
    }

    /** A worker killed after Composer wrote the new lock leaves one that says both have moved. */
    #[Test]
    public function what_goes_along_is_read_from_the_lock_a_cut_off_run_gets_back(): void
    {
        $this->forum(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1']);
        $lock = $this->paths()->base.'/composer.lock';
        $runs = $this->app()->getContainer()->make(RunStore::class);
        $runs->save(Run::start('cut-off', time() - 120)->enteredPhase('apply', time() - 30)->failed('the worker stopped', 'queue worker', time() - 30, 'failed'));

        $old = (array) json_decode((string) file_get_contents($lock), true);
        $this->write($runs->dir().'/cut-off/composer.lock.before', $old);
        $this->write($lock, ['packages' => array_map(fn (array $package): array => ['version' => 'v2.1.2'] + $package, $old['packages'])]);
        touch($lock, time() - 60);

        $this->assertSame(['flarum/core', 'flarum/tags'], $this->start(['packages' => ['flarum/core']])->requested());
        $this->assertSame($old, json_decode((string) file_get_contents($lock), true));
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

    /**
     * @param array<string,string> $require
     * @param array<string,string> $along
     */
    protected function forum(array $require, string $refused = 'flarum/tags', array $along = ['flarum/tags' => 'v2.1.2']): void
    {
        $base = $this->paths()->base;

        $this->write($base.'/composer.json', ['require' => $require]);
        $this->write($base.'/composer.lock', ['packages' => array_map(
            fn (string $name, string $type): array => ['name' => $name, 'type' => $type, 'version' => 'v2.1.1', 'require' => ['flarum/core' => '^2.1.1']],
            ['flarum/core', $refused, 'flarum/flags'],
            ['library', 'flarum-extension', 'flarum-extension']
        )]);
        $this->write($this->paths()->storage.'/extension-manager/updates.json', ['checkedAt' => time(), 'updates' => [
            'flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2', 'conflict' => [$refused => '<2.1.2'], 'along' => $along],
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
}
