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
use Flarum\ExtensionManager\Work\NoDownload;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Packages the plan cannot download: a git source and no dist in the lock, as
 * Composer records every package on a git host it does not know (kbexit/warble
 * on a Forgejo, flarum/framework#5995), a metapackage without a dist, or a
 * path repository. The plan stops before anything is downloaded, puts both
 * manifests back, and says what to run on the command line instead.
 */
class SourceOnlyPackageTest extends TestCase
{
    private const string OLD = 'f3630a44856842d25c37cd5e780139d5652a3ed3';
    private const string NEW = '2c40f51265e42ae7b8bdb344ebfc2634b21503fa';

    private string $dir;

    /** @var array<string,string> requirements the run may raise */
    private array $repin = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/em-source-only-'.bin2hex(random_bytes(6));

        foreach (['project', 'work', 'home'] as $dir) {
            mkdir($this->dir.'/'.$dir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_the_lock_diff_names_what_has_nothing_to_download(): void
    {
        $after = ['packages' => [
            ['name' => 'kbexit/warble', 'version' => '2.0.1', 'source' => ['type' => 'git', 'url' => 'https://linkrobins.com/KBExit/flarum-warble.git', 'reference' => self::NEW]],
            ['name' => 'acme/local', 'version' => '1.0.0', 'dist' => ['type' => 'path', 'url' => '/srv/local']],
            ['name' => 'acme/normal', 'version' => '1.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.test/normal.zip']],
            ['name' => 'acme/meta', 'version' => '1.0.0', 'type' => 'metapackage'],
            ['name' => 'kbexit/still', 'version' => '1.0.0', 'source' => ['type' => 'git', 'url' => 'https://linkrobins.com/KBExit/still.git', 'reference' => self::OLD]],
        ]];
        $changes = [
            new Change(Change::REPLACE, 'kbexit/warble', '2.0.0', '2.0.1'),
            new Change(Change::ADD, 'acme/local', null, '1.0.0'),
            new Change(Change::REPLACE, 'acme/normal', '0.9.0', '1.0.0'),
            new Change(Change::REPLACE, 'acme/meta', '0.9.0', '1.0.0'),
            new Change(Change::REMOVE, 'kbexit/gone', '1.0.0'),
        ];

        // kbexit/still is in the lock but not changing; kbexit/gone is going.
        $this->assertSame(['kbexit/warble', 'acme/local', 'acme/meta'], array_keys((new LockDiff())->withoutDownload($changes, $after)));
    }

    public function test_an_update_stops_while_planning_and_puts_both_manifests_back(): void
    {
        $this->project(installed: '2.0.0');
        $json = (string) file_get_contents($this->dir.'/project/composer.json');
        $lock = (string) file_get_contents($this->dir.'/project/composer.lock');

        $message = $this->refused(['kbexit/warble'], 'update');

        $this->assertSame(
            "The author of kbexit/warble publishes no download for it, and Composer needs git\non the server to install it. Nothing was downloaded or changed. To make this\nchange, run these on the command line instead, in this order. The three after\nComposer run the new code's migrations, publish its assets and clear Flarum's\ncache:\n\ncomposer update kbexit/warble --with-dependencies\nphp flarum migrate\nphp flarum assets:publish\nphp flarum cache:clear",
            $message
        );
        $this->assertSame($json, file_get_contents($this->dir.'/project/composer.json'), 'composer.json is put back');
        $this->assertSame($lock, file_get_contents($this->dir.'/project/composer.lock'), 'composer.lock is put back');
        $this->assertFileDoesNotExist($this->dir.'/work/plan.json');
        $this->assertDirectoryDoesNotExist($this->dir.'/work/staging');
    }

    public function test_a_first_install_stops_and_composer_json_is_put_back(): void
    {
        $this->project();
        $json = (string) file_get_contents($this->dir.'/project/composer.json');
        $lock = (string) file_get_contents($this->dir.'/project/composer.lock');

        $message = $this->refused(['kbexit/warble', 'acme/normal'], 'install');

        $this->assertStringStartsWith('The author of kbexit/warble publishes no download for it', $message);
        $this->assertStringEndsWith("\n\ncomposer require kbexit/warble acme/normal", $message);
        $this->assertSame($json, file_get_contents($this->dir.'/project/composer.json'), 'require\'s edit is undone');
        $this->assertSame($lock, file_get_contents($this->dir.'/project/composer.lock'));
    }

    public function test_a_path_repository_stops_the_plan(): void
    {
        $local = $this->dir.'/local';
        mkdir($local);
        file_put_contents($local.'/composer.json', json_encode(['name' => 'acme/local', 'version' => '1.0.0']));
        $this->project(extra: [['type' => 'path', 'url' => $local, 'options' => ['symlink' => false]]]);

        $message = $this->refused(['acme/local'], 'install');

        $this->assertStringStartsWith('acme/local comes from a folder on this server (a path repository)', $message);
        $this->assertStringEndsWith("\n\ncomposer require acme/local", $message);
    }

    /** Each kind gets its own reason, and an install needs no Flarum commands after Composer. */
    public function test_a_git_source_a_metapackage_and_a_path_repository_together_each_get_their_reason(): void
    {
        $local = $this->dir.'/local';
        mkdir($local);
        file_put_contents($local.'/composer.json', json_encode(['name' => 'acme/local', 'version' => '1.0.0']));
        $this->project(extra: [
            ['type' => 'path', 'url' => $local, 'options' => ['symlink' => false]],
            ['type' => 'package', 'package' => [['name' => 'acme/meta', 'version' => '1.0.0', 'type' => 'metapackage', 'require' => (object) []]]],
        ]);

        $message = $this->refused(['kbexit/warble', 'acme/meta', 'acme/local'], 'install');

        $this->assertSame(
            "The author of kbexit/warble publishes no download for it, and Composer needs git\non the server to install it. acme/meta is a metapackage without a download,\nwhich the Extension Manager can't install or update yet. acme/local comes from a\nfolder on this server (a path repository), which the Extension Manager does not\ninstall from. Nothing was downloaded or changed. To make this change, run this\nwith Composer on the command line instead:\n\ncomposer require kbexit/warble acme/meta acme/local",
            $message
        );
    }

    public function test_a_metapackage_without_a_download_stops_the_plan_and_both_files_are_put_back(): void
    {
        $meta = fn (string $version): array => ['name' => 'acme/meta', 'version' => $version, 'type' => 'metapackage', 'require' => (object) []];
        $this->writeJson('project/composer.json', [
            'require' => ['acme/meta' => '^1.0'],
            'repositories' => [['type' => 'package', 'package' => [$meta('1.0.0'), $meta('1.1.0')]], ['packagist.org' => false]],
        ]);
        $this->writeJson('project/composer.lock', ['packages' => [$meta('1.0.0')], 'packages-dev' => []]);
        $json = (string) file_get_contents($this->dir.'/project/composer.json');
        $lock = (string) file_get_contents($this->dir.'/project/composer.lock');

        $message = $this->refused(['acme/meta'], 'update');

        $this->assertStringStartsWith("acme/meta is a metapackage without a download, which the Extension Manager can't\ninstall or update yet.", $message);
        $this->assertStringNotContainsString('git', $message);
        $this->assertStringEndsWith("\n\ncomposer update acme/meta --with-dependencies\nphp flarum migrate\nphp flarum assets:publish\nphp flarum cache:clear", $message);
        $this->assertSame($json, file_get_contents($this->dir.'/project/composer.json'));
        $this->assertSame($lock, file_get_contents($this->dir.'/project/composer.lock'));
        $this->assertFileDoesNotExist($this->dir.'/work/plan.json');
    }

    public function test_an_installed_package_that_does_not_change_does_not_stop_another_update(): void
    {
        $this->project(installed: '2.0.0', normalUpdate: true);

        $this->steps(['acme/normal'], 'update')->doItem('plan', 'work out what changes', new Run('r1'));

        $plan = $this->plan();
        $this->assertSame(['acme/normal'], array_column($plan['changes'], 'package'));
        $this->assertSame(['acme/normal'], array_keys($plan['sources']));
    }

    public function test_removing_such_a_package_is_not_stopped(): void
    {
        $this->project(installed: '2.0.0');

        $this->steps(['kbexit/warble'], 'remove')->doItem('plan', 'work out what changes', new Run('r1'));

        $this->assertSame([['remove', 'kbexit/warble']], array_map(fn (array $c): array => [$c['op'], $c['package']], $this->plan()['changes']));
    }

    /**
     * "Update all" asks for every extension with a newer version at once, so
     * one of these with a new version stops it every time. It is an update,
     * so its commands end with the same three Flarum commands.
     */
    public function test_update_all_with_one_of_them_suggests_trying_the_others_one_at_a_time(): void
    {
        $this->project(installed: '2.0.0', normalUpdate: true);

        $message = $this->refused(['acme/normal', 'kbexit/warble'], 'update');

        $this->assertStringStartsWith('The author of kbexit/warble publishes no download for it', $message);
        $this->assertStringContainsString('You can try updating the others one at a time.', str_replace("\n", ' ', $message));
        $this->assertStringEndsWith("\n\ncomposer update acme/normal kbexit/warble --with-dependencies\nphp flarum migrate\nphp flarum assets:publish\nphp flarum cache:clear", $message);

        // And one at a time works.
        $this->steps(['acme/normal'], 'update')->doItem('plan', 'work out what changes', new Run('r2'));
        $this->assertSame(['acme/normal'], array_column($this->plan()['changes'], 'package'));
    }

    /**
     * The same Composer options the run passes that decide what moves, and
     * none of the ones that are only there because the run installs the files
     * itself (--no-install, --no-scripts, --no-plugins).
     */
    public function test_the_way_out_uses_the_options_the_run_uses(): void
    {
        $then = ['php flarum migrate', 'php flarum assets:publish', 'php flarum cache:clear'];

        $this->assertSame(['composer update acme/normal --with-dependencies', ...$then], NoDownload::commands('update', ['acme/normal']));
        $this->assertSame(['composer require --no-update "acme/normal:2.0.0"', 'composer update acme/normal --with-dependencies', ...$then], NoDownload::commands('update', ['acme/normal'], ['acme/normal' => '2.0.0']));
        $this->assertSame(["composer update flarum/core 'flarum/*' --with-dependencies", ...$then], NoDownload::commands('update', ['flarum/core']));
        $this->assertSame(['composer require acme/a acme/b'], NoDownload::commands('install', ['acme/a', 'acme/b']));
        $this->assertSame(['composer remove acme/a --no-update-with-dependencies', ...$then], NoDownload::commands('remove', ['acme/a']));
    }

    public function test_the_way_out_names_what_was_asked_for_and_only_the_pins_the_run_raised(): void
    {
        // A dependency that only the new version brings in is not what to run Composer on.
        $this->project(installed: '2.0.0', normalNeedsDep: true);
        // kbexit/dep is not a requirement of the site, so the run does not raise it, and neither may the command.
        $this->repin = ['acme/normal' => '2.0.0', 'kbexit/dep' => '1.0.0'];

        $message = $this->refused(['acme/normal'], 'update');

        $this->assertStringStartsWith('The author of kbexit/dep publishes no download for it', $message);
        $this->assertStringNotContainsString('one at a', $message, 'the package that was asked for is the one that needs it');
        $this->assertStringEndsWith("\n\ncomposer require --no-update \"acme/normal:2.0.0\"\ncomposer update acme/normal --with-dependencies\nphp flarum migrate\nphp flarum assets:publish\nphp flarum cache:clear", $message);
    }

    /**
     * A raised version comes from the package's metadata, and Composer takes
     * almost anything after a `+`. Only a version that is nothing but letters,
     * digits and `._+-` is printed inside a command.
     */
    public function test_a_version_is_only_printed_in_a_command_when_it_is_plain(): void
    {
        foreach (['2.0.0', '2.1.0-beta.5', 'dev-main', 'v1.0.0+build.7', '1.0.0_rc1'] as $plain) {
            $this->assertTrue(NoDownload::isPlain($plain), $plain);
        }

        foreach (['2.0.0+$(id)', '2.0.0+`id`', "2.0.0\n", "2.0.0\nid", '2.0.0;id', '2.0.0 ', '2.0.0"', '', '2.0.0|id', '^2.0'] as $unsafe) {
            $this->assertFalse(NoDownload::isPlain($unsafe), var_export($unsafe, true));
        }

        $this->assertSame(
            ['composer update acme/normal --with-dependencies', 'php flarum migrate', 'php flarum assets:publish', 'php flarum cache:clear'],
            NoDownload::commands('update', ['acme/normal'], ['acme/normal' => '2.0.0+$(id)'])
        );
    }

    /** Two raised, one of them not plain: that one is left to the admin, and its version is printed nowhere. */
    public function test_a_raised_version_that_is_not_plain_is_left_to_raise_by_hand(): void
    {
        $this->project(installed: '2.0.0', normalNeedsDep: true);
        $this->repin = ['acme/normal' => '2.0.0', 'kbexit/warble' => '2.0.1+$(id)'];

        $message = $this->refused(['acme/normal', 'kbexit/warble'], 'update');

        $this->assertStringNotContainsString('$(id)', $message);
        $this->assertStringContainsString('Before the commands below, raise the requirement for kbexit/warble in composer.json to the new version by hand.', str_replace("\n", ' ', $message));
        $this->assertStringEndsWith("\n\ncomposer require --no-update \"acme/normal:2.0.0\"\ncomposer update acme/normal kbexit/warble --with-dependencies\nphp flarum migrate\nphp flarum assets:publish\nphp flarum cache:clear", $message);
    }

    /** @param list<string> $packages */
    private function refused(array $packages, string $mode): string
    {
        $steps = $this->steps($packages, $mode);

        try {
            $steps->doItem('plan', 'work out what changes', new Run('r1'));
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        throw new Unreached('the plan should have stopped');
    }

    /**
     * kbexit/warble 2.0.0 and 2.0.1 with a git source only, and acme/normal
     * with a dist.
     *
     * @param list<array<string,mixed>> $extra more repositories
     */
    private function project(?string $installed = null, array $extra = [], bool $normalUpdate = false, bool $normalNeedsDep = false): void
    {
        $git = fn (string $name, string $version, string $ref): array => [
            'name' => $name, 'version' => $version,
            'source' => ['type' => 'git', 'url' => 'https://linkrobins.com/KBExit/'.basename($name).'.git', 'reference' => $ref],
        ];
        $normal = fn (string $version, array $require = []): array => [
            'name' => 'acme/normal', 'version' => $version, 'require' => (object) $require,
            'dist' => ['type' => 'zip', 'url' => "https://example.test/normal-$version.zip"],
        ];
        $packages = [$git('kbexit/warble', '2.0.0', self::OLD), $git('kbexit/warble', '2.0.1', self::NEW), $normal('1.0.0')];
        $require = $installed === null ? [] : ['kbexit/warble' => '^2.0'];
        $locked = $installed === null ? [] : [$git('kbexit/warble', $installed, self::OLD)];

        if ($normalUpdate || $normalNeedsDep) {
            $packages[] = $normal('2.0.0', $normalNeedsDep ? ['kbexit/dep' => '*'] : []);
            $packages[] = $git('kbexit/dep', '1.0.0', self::NEW);
            $require['acme/normal'] = $normalNeedsDep ? '1.0.0' : '*';
            $locked[] = $normal('1.0.0');
        }

        $this->writeJson('project/composer.json', [
            'require' => $require === [] ? (object) [] : $require,
            'repositories' => [...$extra, ['type' => 'package', 'package' => $packages], ['packagist.org' => false]],
        ]);
        $this->writeJson('project/composer.lock', ['packages' => $locked, 'packages-dev' => []]);
    }

    /** @param list<string> $packages */
    private function steps(array $packages, string $mode): ComposerSteps
    {
        $journal = new Journal(EnglishTranslator::make(), $this->dir.'/work/journal.jsonl');
        $php = new PhpBinary(EnglishTranslator::make(), PHP_BINARY, null, '', null, PHP_BINARY, 'cli', 'proc_open');

        return new ComposerSteps(
            translator: EnglishTranslator::make(),
            installPath: $this->dir.'/project',
            workDir: $this->dir.'/work',
            composer: (new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'))->withPhp($php),
            fetcher: new Fetcher(EnglishTranslator::make(), new Client(), $this->dir.'/work/staging'),
            applier: new Applier(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/work/staging', $this->dir.'/work/trash', $journal),
            journal: $journal,
            http: new Client(),
            requested: $packages,
            mode: $mode,
            repin: $this->repin,
        );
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
