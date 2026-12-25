<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Host\PhpBinary;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Plan\LockDiff;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Tests\Unreached;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Fetcher;
use Flarum\ExtensionManager\Work\InstalledRecord;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * A package with a git source and no dist in the lock, as Packagist serves
 * everything hosted outside GitHub, GitLab and Bitbucket (kbexit/warble on a
 * Forgejo, flarum/framework#5995). It used to be planned, never fetched, and
 * fail in apply with "Nothing staged … fetch must run before apply".
 */
class SourceOnlyPackageTest extends TestCase
{
    private const OLD = 'f3630a44856842d25c37cd5e780139d5652a3ed3';
    private const NEW = '2c40f51265e42ae7b8bdb344ebfc2634b21503fa';

    private string $dir;

    private string|false $composerAuth = false;

    /** @var list<string> */
    private array $asked = [];

    /** A Fetcher of the test's own, in place of the one steps() builds. */
    private ?Fetcher $fetcherAs = null;

    /** @var array<string,string> requirements the run may raise */
    private array $repin = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/em-source-only-'.bin2hex(random_bytes(6));

        foreach (['project', 'work', 'home'] as $dir) {
            mkdir($this->dir.'/'.$dir, 0775, true);
        }

        $this->composerAuth = getenv('COMPOSER_AUTH');
        putenv('COMPOSER_AUTH');
        unset($_SERVER['COMPOSER_AUTH'], $_ENV['COMPOSER_AUTH']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));

        if ($this->composerAuth !== false) {
            putenv('COMPOSER_AUTH='.$this->composerAuth);
            $_SERVER['COMPOSER_AUTH'] = $this->composerAuth;
        }
    }

    // ── the plan ────────────────────────────────────────────────────────

    public function test_the_lock_diff_names_what_has_no_archive(): void
    {
        $after = ['packages' => [
            ['name' => 'a/normal', 'version' => '2.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.com/a.zip']],
            ['name' => 'kbexit/warble', 'version' => '2.0.1', 'source' => ['type' => 'git', 'url' => 'https://linkrobins.com/KBExit/flarum-warble.git', 'reference' => self::NEW]],
            ['name' => 'a/local', 'version' => '1.0.0', 'dist' => ['type' => 'path', 'url' => '../local']],
        ]];
        $changes = [
            new Change(Change::REPLACE, 'a/normal', '1.0.0', '2.0.0'),
            new Change(Change::REPLACE, 'kbexit/warble', '2.0.0', '2.0.1'),
            new Change(Change::ADD, 'a/local', null, '1.0.0'),
            new Change(Change::REMOVE, 'a/gone', '1.0.0', null),
        ];

        $this->assertSame(['kbexit/warble', 'a/local'], array_keys((new LockDiff())->withoutArchive($changes, $after)));
        $this->assertSame(['a/normal'], array_keys((new LockDiff())->sources($after)), 'a path is not an archive to download');
    }

    public function test_an_update_plans_the_archive_of_the_locked_commit(): void
    {
        $this->project(installed: '2.0.0');

        $steps = $this->steps(['kbexit/warble'], 'update', $this->forge());
        $steps->doItem('plan', 'work out what changes', new Run('r1'));
        $this->assertSame([], $this->asked, 'the resolve asks no forge: that is the next step');
        $steps->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));

        $this->assertSame([
            'url' => 'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::NEW.'.zip',
            'type' => 'zip',
            'reference' => self::NEW,
            'shasum' => null,
            'from' => 'source',
        ], $this->plan()['sources']['kbexit/warble']);
        $this->assertSame(['https://linkrobins.com/KBExit/flarum-warble/archive/'.self::NEW.'.zip'], $this->asked, 'one probe, for the new commit');
    }

    public function test_a_first_install_beside_a_normal_package_fetches_both(): void
    {
        $this->project();

        $steps = $this->steps(['kbexit/warble', 'acme/normal'], 'install', $this->forge());
        $steps->doItem('plan', 'work out what changes', new Run('r1'));
        $steps->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));

        $this->assertSame(['acme/normal', 'kbexit/warble'], $steps->itemsFor('fetch', new Run('r1')));
        $this->assertArrayNotHasKey('from', $this->plan()['sources']['acme/normal']);

        $steps->doItem('fetch', 'kbexit/warble', new Run('r1'));
        $this->assertSame('kbexit/warble', json_decode((string) file_get_contents($this->dir.'/work/staging/kbexit/warble/composer.json'), true)['name']);
    }

    public function test_nothing_answering_stops_the_plan_and_names_the_way_out(): void
    {
        $this->project(installed: '2.0.0');
        $lock = (string) file_get_contents($this->dir.'/project/composer.lock');

        $steps = $this->steps(['kbexit/warble'], 'update', fn () => [200, '<html>Not found</html>']);
        $steps->doItem('plan', 'work out what changes', new Run('r1'));

        try {
            $steps->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));

            throw new Unreached('the plan should have stopped');
        } catch (RuntimeException $e) {
            $this->assertSame(
                "kbexit/warble has no download in the lock file, and no archive of its commit\ncould be downloaded from its git host. Nothing was downloaded or changed. To\nmake this change, run these with Composer on the command line instead:\n\ncomposer update kbexit/warble --with-dependencies",
                $e->getMessage()
            );
        }

        $this->assertSame([], array_filter($this->plan()['sources'], fn ($s) => ($s['from'] ?? null) === 'source'));
        $this->assertSame($lock, file_get_contents($this->dir.'/project/composer.lock'), 'the lock is put back');
        $this->assertDirectoryDoesNotExist($this->dir.'/work/staging');
    }

    public function test_a_path_repository_stops_the_plan_before_any_request(): void
    {
        $local = $this->dir.'/local';
        mkdir($local);
        file_put_contents($local.'/composer.json', json_encode(['name' => 'acme/local', 'version' => '1.0.0']));
        $this->project(extra: [['type' => 'path', 'url' => $local, 'options' => ['symlink' => false]]]);

        $steps = $this->steps(['acme/local'], 'install', $this->forge());
        $steps->doItem('plan', 'work out what changes', new Run('r1'));

        try {
            $steps->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));

            throw new Unreached('the plan should have stopped');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('acme/local comes from a folder on this server (a path repository)', $e->getMessage());
            $this->assertStringEndsWith("\n\ncomposer require acme/local", $e->getMessage());
        }

        $this->assertSame([], $this->asked);
    }

    /**
     * A host's kill is a fatal error nothing catches: the request is gone and
     * archives.json says the ask began and did not end. The next request
     * carries on from there, with no new resolve.
     */
    public function test_a_request_cut_off_while_asking_is_carried_on_and_ends(): void
    {
        $this->project(installed: '2.0.0');
        $this->steps(['kbexit/warble'], 'update', $this->forge())->doItem('plan', 'work out what changes', new Run('r1'));
        $lock = (string) file_get_contents($this->dir.'/project/composer.lock');
        $killed = fn (int $times) => file_put_contents($this->dir.'/work/archives.json', json_encode(['kbexit/warble' => ['attempts' => $times, 'done' => false]]));

        $killed(1);
        $this->steps(['kbexit/warble'], 'update', $this->forge())->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));
        $this->assertSame(1, count($this->asked), 'asked again');
        $this->assertSame($lock, file_get_contents($this->dir.'/project/composer.lock'), 'no new resolve');
        $this->assertSame('source', $this->plan()['sources']['kbexit/warble']['from']);

        // Cut off three times: not asked a fourth, and refused by name.
        $killed(3);

        try {
            $this->steps(['kbexit/warble'], 'update', $this->forge())->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));

            throw new Unreached('the plan should have stopped');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('kbexit/warble has no download', $e->getMessage());
        }

        $this->assertSame([], $this->asked);
    }

    public function test_a_long_list_is_asked_over_several_requests(): void
    {
        $this->project(installed: '2.0.0', more: 3);
        $steps = new class(...$this->stepArgs(['kbexit/warble', 'kbexit/w1', 'kbexit/w2', 'kbexit/w3'], 'update', $this->forge())) extends ComposerSteps {
            protected function archiveBudget(): float
            {
                return 0.0;
            }
        };
        $steps->doItem('plan', 'work out what changes', new Run('r1'));

        $waits = 0;

        while (true) {
            try {
                $steps->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));
                break;
            } catch (\Flarum\ExtensionManager\Run\NotYet $e) {
                $waits++;
                $this->assertStringStartsWith('Looked for downloads at git hosts for '.$waits.' of 4 packages', $e->getMessage());
            }
        }

        $this->assertSame(3, $waits, 'one package a request');
        $this->assertCount(4, array_filter($this->plan()['sources'], fn ($s) => ($s['from'] ?? null) === 'source'));
    }

    public function test_the_way_out_names_what_was_asked_for_with_any_pin_raised(): void
    {
        $this->assertSame(['composer update acme/normal --with-dependencies'], ComposerSteps::wayOut('update', ['acme/normal']));
        $this->assertSame(['composer require --no-update "acme/normal:2.0.0"', 'composer update acme/normal --with-dependencies'], ComposerSteps::wayOut('update', ['acme/normal'], ['acme/normal' => '2.0.0']));
        $this->assertSame(['composer require acme/a acme/b'], ComposerSteps::wayOut('install', ['acme/a', 'acme/b']));

        // A dependency that only the new version brings in is not what to run Composer on.
        $this->project(installed: '2.0.0', normalNeedsWarble: true);
        $this->repin = ['acme/normal' => '2.0.0'];
        $steps = $this->steps(['acme/normal'], 'update', fn () => [404, 'no']);
        $steps->doItem('plan', 'work out what changes', new Run('r1'));

        try {
            $steps->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));

            throw new Unreached('the plan should have stopped');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('kbexit/dep has no download', $e->getMessage());
            $this->assertStringEndsWith("\n\ncomposer require --no-update \"acme/normal:2.0.0\"\ncomposer update acme/normal --with-dependencies", $e->getMessage());
        }
    }

    public function test_a_metapackage_moves_in_the_record_and_never_in_vendor(): void
    {
        $this->project(installed: '2.0.0', meta: true);
        $steps = $this->steps(['acme/meta'], 'install', $this->forge());
        $steps->doItem('plan', 'work out what changes', new Run('r1'));
        $steps->doItem('plan', ComposerSteps::ARCHIVES, new Run('r1'));

        $this->assertSame([], $this->plan()['changes'], 'no files to swap');
        $this->assertSame(['acme/meta'], array_column($this->plan()['metadataOnly'], 'package'));
        $this->assertSame([], $this->asked, 'nothing to download');
        $this->assertSame([], $steps->itemsFor('apply', new Run('r1')));
        $this->assertContains('register', $steps->itemsFor('finalise', new Run('r1')), 'the record still learns about it');
    }

    // ── Composer afterwards ─────────────────────────────────────────────

    public function test_the_record_says_the_package_came_from_the_archive(): void
    {
        $this->project(installed: '2.0.1');
        file_put_contents($this->dir.'/work/plan.json', json_encode(['sources' => ['kbexit/warble' => [
            'url' => 'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::NEW.'.zip', 'type' => 'zip', 'reference' => self::NEW, 'shasum' => null, 'from' => 'source',
        ]]]));
        mkdir($this->dir.'/project/vendor/composer', 0775, true);

        (new InstalledRecord(EnglishTranslator::make(), $this->dir.'/project', $this->dir.'/work'))->syncFromLock();
        $entry = $this->recorded('kbexit/warble');

        $this->assertSame('dist', $entry['installation-source']);
        $this->assertSame(['type' => 'zip', 'url' => 'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::NEW.'.zip'], $entry['dist']);
        $this->assertSame(self::NEW, $entry['source']['reference']);

        // A later run that leaves it alone keeps saying so; one that is put
        // back to another commit no longer can.
        (new InstalledRecord(EnglishTranslator::make(), $this->dir.'/project'))->syncFromLock();
        $this->assertSame('dist', $this->recorded('kbexit/warble')['installation-source']);

        $this->project(installed: '2.0.0');
        (new InstalledRecord(EnglishTranslator::make(), $this->dir.'/project', $this->dir.'/work'))->syncFromLock();
        $this->assertSame('source', $this->recorded('kbexit/warble')['installation-source']);
        $this->assertArrayNotHasKey('dist', $this->recorded('kbexit/warble'));
    }

    public function test_a_commit_written_in_capitals_is_still_found(): void
    {
        $this->project(installed: '2.0.1', upper: true);
        file_put_contents($this->dir.'/work/plan.json', json_encode(['sources' => ['kbexit/warble' => [
            'url' => 'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::NEW.'.zip', 'type' => 'zip', 'reference' => self::NEW, 'shasum' => null, 'from' => 'source',
        ]]]));
        mkdir($this->dir.'/project/vendor/composer', 0775, true);

        (new InstalledRecord(EnglishTranslator::make(), $this->dir.'/project', $this->dir.'/work'))->syncFromLock();

        $this->assertSame('dist', $this->recorded('kbexit/warble')['installation-source']);
        $this->assertSame(strtoupper(self::NEW), $this->recorded('kbexit/warble')['source']['reference'], 'the lock keeps its own spelling');
    }

    /** A development version from git, updated to a release at the same commit, then undone. */
    public function test_an_undo_to_a_git_checkout_at_the_same_commit_records_the_checkout(): void
    {
        $this->project(installed: '2.0.1');
        file_put_contents($this->dir.'/work/plan.json', json_encode(['sources' => ['kbexit/warble' => [
            'url' => 'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::NEW.'.zip', 'type' => 'zip', 'reference' => self::NEW, 'shasum' => null, 'from' => 'source',
        ]]]));
        mkdir($this->dir.'/project/vendor/kbexit/warble/.git', 0775, true);
        mkdir($this->dir.'/project/vendor/composer', 0775, true);

        (new InstalledRecord(EnglishTranslator::make(), $this->dir.'/project', $this->dir.'/work'))->syncFromLock();

        $this->assertSame('source', $this->recorded('kbexit/warble')['installation-source']);
        $this->assertArrayNotHasKey('dist', $this->recorded('kbexit/warble'));
    }

    /**
     * Real Composer and real git, from a repository on disk. Recorded as
     * `source` with no .git folder (what the record said before), the next
     * `composer update` stops; recorded as the archive it came from, Composer
     * has nothing to do on `install`, and `update` and `remove` both work.
     */
    public function test_composer_carries_on_from_a_package_installed_from_its_archive(): void
    {
        $composer = dirname((new \ReflectionClass(\Composer\Composer::class))->getFileName(), 3).'/bin/composer';

        if (! is_file($composer) || trim((string) shell_exec('command -v git')) === '') {
            $this->markTestSkipped('Needs Composer and git.');
        }

        [$c1, $c2] = $this->gitRepository();
        $runner = new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', $composer, $this->dir.'/home');

        foreach (['source' => false, 'archive' => true] as $label => $recordedAsArchive) {
            exec('rm -rf '.escapeshellarg($this->dir.'/project').' '.escapeshellarg($this->dir.'/work'));
            mkdir($this->dir.'/project/vendor/composer', 0775, true);
            mkdir($this->dir.'/work', 0775, true);

            $this->writeJson('project/composer.json', [
                'repositories' => [['type' => 'package', 'package' => [$this->gitPackage('1.0.0', $c1), $this->gitPackage('2.0.0', $c2)]], ['packagist.org' => false]],
                'require' => ['acme/widget' => '1.0.0'],
            ]);
            $this->assertSame(0, $runner->run(['update', '--no-install', '--no-scripts'])['code'], $label);

            // What the fetch and apply phases leave: the commit's files, no .git.
            exec('git -C '.escapeshellarg($this->dir.'/repo').' archive --prefix=widget/ -o '.escapeshellarg($this->dir.'/w.zip').' '.$c1);
            $zip = new \ZipArchive();
            $zip->open($this->dir.'/w.zip');
            $zip->extractTo($this->dir.'/unpacked');
            $zip->close();
            @mkdir($this->dir.'/project/vendor/acme', 0775, true);
            rename($this->dir.'/unpacked/widget', $this->dir.'/project/vendor/acme/widget');
            rmdir($this->dir.'/unpacked');

            file_put_contents($this->dir.'/work/plan.json', json_encode(['sources' => $recordedAsArchive ? ['acme/widget' => [
                'url' => 'https://forge.example/acme/widget/archive/'.$c1.'.zip', 'type' => 'zip', 'reference' => $c1, 'shasum' => null, 'from' => 'source',
            ]] : []]));
            (new InstalledRecord(EnglishTranslator::make(), $this->dir.'/project', $this->dir.'/work'))->syncFromLock();

            $dry = $runner->run(['install', '--no-scripts', '--dry-run']);
            $this->assertSame(0, $dry['code'], $label.': '.$dry['output']);
            $this->assertStringContainsString('Nothing to install, update or remove', $dry['output'], $label);

            $this->writeJson('project/composer.json', json_decode((string) file_get_contents($this->dir.'/project/composer.json'), true) + ['minimum-stability' => 'stable']);
            $json = json_decode((string) file_get_contents($this->dir.'/project/composer.json'), true);
            $json['require']['acme/widget'] = '2.0.0';
            $this->writeJson('project/composer.json', $json);

            $update = $runner->run(['update', 'acme/widget', '--no-scripts', '--no-interaction']);

            if (! $recordedAsArchive) {
                $this->assertNotSame(0, $update['code']);
                $this->assertStringContainsString('The .git directory is missing from', $update['output']);
                continue;
            }

            $this->assertSame(0, $update['code'], $update['output']);
            $this->assertSame('2', trim((string) file_get_contents($this->dir.'/project/vendor/acme/widget/VERSION')));
            $this->assertSame('source', $this->recorded('acme/widget')['installation-source'], 'Composer cloned it');

            $remove = $runner->run(['remove', 'acme/widget', '--no-scripts', '--no-interaction']);
            $this->assertSame(0, $remove['code'], $remove['output']);
            $this->assertDirectoryDoesNotExist($this->dir.'/project/vendor/acme/widget');
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Answers every address with an archive of kbexit/warble, recording what was asked. */
    private function forge(): callable
    {
        $zip = $this->dir.'/forge.zip';
        $archive = new \ZipArchive();
        $archive->open($zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addFromString('flarum-warble/composer.json', '{"name":"kbexit/warble"}');
        $archive->close();

        return fn () => [200, (string) file_get_contents($zip)];
    }

    /**
     * kbexit/warble 2.0.0 and 2.0.1 with a git source only, and acme/normal
     * with a dist.
     *
     * @param list<array<string,mixed>> $extra more repositories
     */
    private function project(?string $installed = null, array $extra = [], int $more = 0, bool $normalNeedsWarble = false, bool $meta = false, bool $upper = false): void
    {
        $warble = fn (string $version, string $ref, string $owner, string $name = 'kbexit/warble') => [
            'name' => $name, 'version' => $version,
            'source' => ['type' => 'git', 'url' => "https://linkrobins.com/$owner/flarum-warble.git", 'reference' => $upper ? strtoupper($ref) : $ref],
        ];
        $packages = [
            $warble('2.0.0', self::OLD, 'Karl'),
            $warble('2.0.1', self::NEW, 'KBExit'),
            ['name' => 'acme/normal', 'version' => '1.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.test/normal.zip']],
        ];
        $require = $installed === null ? [] : ['kbexit/warble' => '^2.0'];

        // More packages like it, each needing the next, so one update moves them all.
        for ($i = 1; $i <= $more; $i++) {
            $packages[] = $warble('1.0.0', str_repeat((string) $i, 40), 'KBExit', "kbexit/w$i");
            $packages[] = $warble('1.1.0', str_repeat(dechex(9 + $i), 40), 'KBExit', "kbexit/w$i");
            $require["kbexit/w$i"] = '^1.0';
        }

        if ($normalNeedsWarble) {
            $packages[] = ['name' => 'acme/normal', 'version' => '2.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.test/normal2.zip'], 'require' => ['kbexit/dep' => '*']];
            $packages[] = $warble('1.0.0', self::NEW, 'KBExit', 'kbexit/dep');
            $require['acme/normal'] = '1.0.0';
        }

        if ($meta) {
            $packages[] = ['name' => 'acme/meta', 'version' => '1.0.0', 'type' => 'metapackage', 'source' => ['type' => 'git', 'url' => 'https://linkrobins.com/KBExit/meta.git', 'reference' => self::NEW]];
        }

        $this->writeJson('project/composer.json', [
            'require' => $require === [] ? (object) [] : $require,
            'repositories' => [...$extra, ['type' => 'package', 'package' => $packages], ['packagist.org' => false]],
        ]);

        $locked = array_values(array_filter($packages, fn ($p) => ($p['name'] === 'kbexit/warble' && $p['version'] === $installed)
            || ($p['name'] === 'acme/normal' && $normalNeedsWarble && $p['version'] === '1.0.0')
            || (str_starts_with($p['name'], 'kbexit/w') && $p['name'] !== 'kbexit/warble' && $p['version'] === '1.0.0')));
        $this->writeJson('project/composer.lock', ['packages' => $locked, 'packages-dev' => []]);
    }

    /**
     * @param callable(string):array{0:int,1:string} $answer
     * @param list<string> $packages
     */
    private function steps(array $packages, string $mode, callable $answer): ComposerSteps
    {
        return new ComposerSteps(...$this->stepArgs($packages, $mode, $answer));
    }

    /**
     * @param list<string> $packages
     * @return array<string,mixed> ComposerSteps' arguments by name
     */
    private function stepArgs(array $packages, string $mode, callable $answer): array
    {
        $this->asked = [];
        $http = new Client(['handler' => function (RequestInterface $request, array $options) use ($answer) {
            $this->asked[] = (string) $request->getUri();
            [$status, $body] = $answer((string) $request->getUri());
            $response = new Response($status);
            isset($options['on_headers']) && $options['on_headers']($response);

            if (($options['sink'] ?? null) instanceof \Psr\Http\Message\StreamInterface) {
                $options['sink']->write($body);
            } elseif (is_string($options['sink'] ?? null)) {
                file_put_contents($options['sink'], $body);
            }

            return Create::promiseFor($response);
        }]);

        $fetcher = $this->fetcherAs ?? new class(EnglishTranslator::make(), $http, $this->dir.'/work/staging') extends Fetcher {
            protected function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        };

        $journal = new Journal(EnglishTranslator::make(), $this->dir.'/work/journal.jsonl');
        $php = new PhpBinary(EnglishTranslator::make(), PHP_BINARY, null, '', null, PHP_BINARY, 'cli', 'proc_open');

        return [
            'translator' => EnglishTranslator::make(),
            'installPath' => $this->dir.'/project',
            'workDir' => $this->dir.'/work',
            'composer' => (new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'))->withPhp($php),
            'fetcher' => $fetcher,
            'applier' => new Applier(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/work/staging', $this->dir.'/work/trash', $journal),
            'journal' => $journal,
            'http' => new Client(),
            'requested' => $packages,
            'mode' => $mode,
            'repin' => $this->repin,
        ];
    }

    /** @return array{0:string,1:string} the two commits */
    private function gitRepository(): array
    {
        $repo = $this->dir.'/repo';
        mkdir($repo);
        $git = 'git -C '.escapeshellarg($repo).' -c user.email=t@example.test -c user.name=t -c commit.gpgsign=false ';
        exec($git.'init -q');
        $commits = [];

        foreach (['1', '2'] as $v) {
            file_put_contents($repo.'/composer.json', json_encode(['name' => 'acme/widget']));
            file_put_contents($repo.'/VERSION', $v);
            exec($git.'add -A');
            exec($git.'commit -q -m v'.$v);
            $commits[] = trim((string) shell_exec($git.'rev-parse HEAD'));
        }

        return [$commits[0], $commits[1]];
    }

    private function gitPackage(string $version, string $ref): array
    {
        return ['name' => 'acme/widget', 'version' => $version, 'source' => ['type' => 'git', 'url' => $this->dir.'/repo', 'reference' => $ref]];
    }

    /** @return array<string,mixed> */
    private function recorded(string $name): array
    {
        $record = json_decode((string) file_get_contents($this->dir.'/project/vendor/composer/installed.json'), true);

        foreach ($record['packages'] as $entry) {
            if ($entry['name'] === $name) {
                return $entry;
            }
        }

        $this->fail("$name is not recorded");
    }

    /** @return array<string,mixed> */
    private function plan(): array
    {
        return (array) json_decode((string) file_get_contents($this->dir.'/work/plan.json'), true);
    }

    private function writeJson(string $relative, array $data): void
    {
        file_put_contents($this->dir.'/'.$relative, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
