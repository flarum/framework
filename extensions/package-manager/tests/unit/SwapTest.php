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
use Flarum\ExtensionManager\Apply\Rollback;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Apply\Swapper;
use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Host\UpdaterToken;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\Unfinished;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Registrar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A swap of 40 packages SIGKILLed partway (the CrashRecoveryTest harness), then
 * Run\Unfinished settling it: everything swapped and registered, or everything
 * put back. The request-level entry point (web-reset.php under real Composer,
 * with autoload.files) is covered by the env-matrix kill scenario; Composer is
 * faked here.
 */
class SwapTest extends TestCase
{
    private const COUNT = 40;

    private const RUN = 'r20261202-000000-abcdef';

    private string $root;

    /** @var list<list<string>> what the fake Composer was asked to do */
    public static array $composerCalls = [];

    public static bool $composerFails = false;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/mw-swap-'.bin2hex(random_bytes(4));
        self::$composerCalls = [];
        self::$composerFails = false;

        foreach ($this->names() as $name) {
            $this->tree($this->site('vendor/'.$name), "old $name");
            $this->tree($this->work('staging/'.$name), "new $name");
        }

        @mkdir($this->site('vendor/composer'), 0775, true);
        file_put_contents($this->site('vendor/composer/installed.json'), json_encode(['packages' => []]));
        file_put_contents($this->site('composer.json'), '{"require":{}}');
        file_put_contents($this->site('composer.lock'), json_encode(['packages' => array_map(fn ($n) => ['name' => $n, 'version' => '2.0.0'], $this->names())]));
        file_put_contents($this->work('composer.json.before'), '{"require":{}}');
        file_put_contents($this->work('composer.lock.before'), json_encode(['packages' => array_map(fn ($n) => ['name' => $n, 'version' => '1.0.0'], $this->names())]));
        $this->writePlan($this->plan());

        $store = new RunStore(EnglishTranslator::make(), $this->site('storage/extension-manager/runs'));
        $store->save(Run::start(self::RUN, time())->enteredPhase('apply', time())->withItems([ComposerSteps::SWAP], time()));

        Swapping::begin(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwx '.escapeshellarg($this->root).' 2>/dev/null; rm -rf '.escapeshellarg($this->root));
    }

    public static function killPoints(): array
    {
        return [
            'before the 20th package is touched' => ['journalled'],
            'the 20th package moved aside, its new one not in yet' => ['stashed'],
            'the 20th package in place, not yet recorded' => ['installed'],
        ];
    }

    #[DataProvider('killPoints')]
    public function test_a_swap_killed_halfway_is_finished_by_the_next_request(string $killAt): void
    {
        $this->assertNotSame(0, $this->swapKilledAt($killAt, 'acme/p20'));
        $this->assertSame('old acme/p30', $this->content('vendor/acme/p30'), 'the kill was supposed to leave later packages untouched');

        $this->assertSame('finished', $this->unfinished()->settle(Swapping::FORWARD));

        foreach ($this->names() as $i => $name) {
            $this->assertSame("new $name", $this->content("vendor/$name"), "$name was not swapped");
        }
        $this->assertSame('old acme/p20', trim((string) file_get_contents($this->site('storage/extension-manager/trash/acme+p20@1.0.0/file.txt'))));
        $this->assertCount(self::COUNT, json_decode((string) file_get_contents($this->site('vendor/composer/installed.json')), true)['packages']);
        $this->assertContains(['install', '--no-scripts'], self::$composerCalls, 'the autoloader was not rebuilt');
        $this->assertNull(Swapping::read($this->site('vendor')), 'the site would keep answering "being updated"');
    }

    /**
     * The apply item ran again after a recovery (or after a
     * kill once registered) and withdrew the autoload.files entries the rebuild
     * had written, for good. With core in the plan every request then fataled.
     */
    public function test_running_the_swap_again_after_it_was_registered_keeps_the_autoload_entries(): void
    {
        $this->swapKilledAt('completed', 'acme/p20');
        $this->assertSame('finished', $this->unfinished()->settle(Swapping::FORWARD));
        $this->assertSame(1, $this->storedRun()?->index, 'recovery did not record the swap item as done');

        $entries = $this->site('vendor/composer/autoload_files.php');
        file_put_contents($entries, "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n    '0123456789abcdef0123456789abcdef' => \$vendorDir . '/acme/p3/src/Deep.php',\n);\n");
        self::$composerCalls = [];
        Swapping::begin(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN);

        $this->unfinished()->settle(Swapping::FORWARD);

        $this->assertStringContainsString('/acme/p3/src/Deep.php', (string) file_get_contents($entries), 'the rebuilt entry was withdrawn again');
    }

    /** Once the core bridge has started, a failure after it never puts the old files back. */
    public function test_a_failure_after_the_core_bridge_started_never_puts_files_back(): void
    {
        $this->withCore();
        $plan = array_map(fn ($r) => Change::fromArray($r), json_decode((string) file_get_contents($this->work('plan.json')), true)['changes']);

        try {
            $this->finisher()->finishOrPutBack($plan, function (): string {
                file_put_contents($this->work(SwapFinisher::BRIDGE_STARTED), (string) time());

                throw new \RuntimeException('the migration ran and then the restore refused');
            });

            throw new Unreached('the failure must be reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('restore refused', $e->getMessage());
        }

        $this->assertSame('new flarum/core', $this->content('vendor/flarum/core'), 'old core files went back over a migrated database');
        $this->assertNotNull(Swapping::read($this->site('vendor')), 'the guard must stay up so the next request finishes forwards');
    }

    /** A finished put-back cut off before the guard came down is never finished forwards. */
    public function test_a_finished_put_back_is_never_redone_forwards(): void
    {
        $before = $this->snapshot();
        exec('rm -rf '.escapeshellarg($this->work('staging/acme/p30')));
        $this->swapKilledAt('stashed', 'acme/p20');
        $this->assertSame('put back', $this->unfinished()->settle(Swapping::FORWARD));

        Swapping::begin(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN);
        $this->assertSame('put back', $this->unfinished()->settle(Swapping::FORWARD));

        $this->assertSame($before, $this->snapshot());
        $this->assertNull(Swapping::read($this->site('vendor')));
    }

    /**
     * A swap that replaces the Extension Manager itself leaves
     * its package absent between two renames. The files entry points at a copy
     * outside the package, which loads the package from the run's staged copy.
     */
    public function test_a_self_update_keeps_the_early_bootstrap_loadable_while_its_package_is_absent(): void
    {
        $own = $this->site('vendor/flarum/extension-manager');
        $staged = $this->work('staging/flarum/extension-manager');
        foreach ([$own, $staged] as $dir) {
            @mkdir($dir.'/bootstrap', 0775, true);
            @mkdir($dir.'/src', 0775, true);
            file_put_contents($dir.'/bootstrap/web-reset.php', '<?php // stub');
        }
        file_put_contents($staged.'/src/Probe.php', '<?php namespace Flarum\\ExtensionManager; class Probe {}');
        $entries = $this->site('vendor/composer/autoload_files.php');
        file_put_contents($entries, "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n    'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' => \$vendorDir . '/flarum/extension-manager/bootstrap/web-reset.php',\n);\n");

        $swapper = new Swapper(EnglishTranslator::make(), $this->applier(), $this->site('vendor'));
        $swapper->protectOwnBootstrap([new Change(Change::REPLACE, 'flarum/extension-manager', '1.0.0', '2.0.0')]);

        $this->assertStringContainsString("'/".Swapper::EARLY_COPY."'", (string) file_get_contents($entries));

        exec('rm -rf '.escapeshellarg($own));
        $early = $this->site('vendor/'.Swapper::EARLY_COPY);
        exec('php -r '.escapeshellarg('require "'.$early.'"; echo class_exists("Flarum\\ExtensionManager\\Probe") ? "loaded" : "missing";'), $out);

        $this->assertSame(['loaded'], $out, 'the early bootstrap could not load the package while it was absent');
    }

    /**
     * A put-back of a self-update, between Rollback's two moves: vendor/ is empty
     * and the trash holds this run's old copy beside a set-aside one and a copy
     * from an earlier run. Only this run's own trash copy may be loaded.
     */
    public function test_the_early_bootstrap_takes_only_this_runs_trash_copy(): void
    {
        $trash = $this->site('storage/extension-manager/trash');
        $this->earlyPackage($trash.'/flarum+extension-manager@2.0.5', 'an earlier run');
        $this->earlyPackage($trash.'/flarum+extension-manager@2.1.0', 'being restored');
        $this->earlyPackage($trash.'/flarum+extension-manager@2.1.0.rolledback', 'set aside');
        $early = $this->earlyCopy('2.1.0', '2.1.1');
        Swapping::back(EnglishTranslator::make(), $this->site('vendor'));

        $this->assertSame('being restored', $this->loadThrough($early));
    }

    /**
     * A move across filesystems deletes its source file by file: the copy in
     * vendor/ can still have its bootstrap while classes are already gone. While
     * the swap is going forwards, the whole staged copy is taken instead.
     */
    public function test_the_early_bootstrap_never_takes_a_half_deleted_copy_in_vendor(): void
    {
        $this->earlyPackage($this->site('vendor/flarum/extension-manager'), 'being deleted');
        unlink($this->site('vendor/flarum/extension-manager/src/Probe.php'));
        $this->earlyPackage($this->work('staging/flarum/extension-manager'), 'staged');
        $early = $this->earlyCopy('2.1.0', '2.1.1');

        $this->assertSame('staged', $this->loadThrough($early));
    }

    /** The copy that a cut-off move has finished copying is whole, whichever way the swap goes. */
    public function test_the_early_bootstrap_prefers_a_copy_whose_move_is_deleting_its_source(): void
    {
        $this->earlyPackage($this->work('staging/flarum/extension-manager'), 'staged, being deleted');
        unlink($this->work('staging/flarum/extension-manager/src/Probe.php'));
        $this->earlyPackage($this->site('vendor/flarum/extension-manager'), 'copied in');
        touch($this->site('vendor/flarum/extension-manager/'.\Flarum\ExtensionManager\Apply\Tree::COPIED));
        $early = $this->earlyCopy('2.1.0', '2.1.1');

        $this->assertSame('copied in', $this->loadThrough($early));
    }

    private function earlyPackage(string $dir, string $label): void
    {
        exec('rm -rf '.escapeshellarg($dir));
        @mkdir($dir.'/bootstrap', 0775, true);
        @mkdir($dir.'/src', 0775, true);
        file_put_contents($dir.'/bootstrap/web-reset.php', '<?php echo '.var_export($label, true).';');
        file_put_contents($dir.'/src/Probe.php', '<?php namespace Flarum\\ExtensionManager; class Probe {}');
    }

    private function earlyCopy(string $from, string $to): string
    {
        $entries = $this->site('vendor/composer/autoload_files.php');
        file_put_contents($entries, "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n    'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' => \$vendorDir . '/flarum/extension-manager/bootstrap/web-reset.php',\n);\n");
        (new Swapper(EnglishTranslator::make(), $this->applier(), $this->site('vendor')))
            ->protectOwnBootstrap([new Change(Change::REPLACE, 'flarum/extension-manager', $from, $to)]);

        return $this->site('vendor/'.Swapper::EARLY_COPY);
    }

    private function loadThrough(string $early): string
    {
        exec('php -r '.escapeshellarg('require "'.$early.'";'), $out);

        return implode("\n", $out);
    }

    /** The swap itself points the entry at the early copy before the package moves. */
    public function test_a_swap_that_replaces_this_package_redirects_its_bootstrap_entry_first(): void
    {
        foreach ([$this->site('vendor/flarum/extension-manager'), $this->work('staging/flarum/extension-manager')] as $dir) {
            $this->tree($dir, $dir);
        }
        $entries = $this->site('vendor/composer/autoload_files.php');
        file_put_contents($entries, "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n    'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' => \$vendorDir . '/flarum/extension-manager/bootstrap/web-reset.php',\n);\n");

        (new Swapper(EnglishTranslator::make(), $this->applier(), $this->site('vendor')))
            ->swapAll([new Change(Change::REPLACE, 'flarum/extension-manager', '1.0.0', '2.0.0')]);

        $this->assertStringContainsString("'/".Swapper::EARLY_COPY."'", (string) file_get_contents($entries));
        $this->assertFileExists($this->site('vendor/'.Swapper::EARLY_COPY));
    }

    /** 2.1.0-beta.3 rehearsal: a put-back left autoload_files.php requiring a removed bootstrap. */
    public function test_a_put_back_whose_rebuild_fails_restores_the_autoloader_from_before_the_swap(): void
    {
        $files = $this->site('vendor/composer/autoload_files.php');
        @mkdir(dirname($files), 0775, true);
        file_put_contents($files, "<?php return []; // before the swap\n");
        file_put_contents($this->site('vendor/autoload.php'), "<?php // before the swap\n");
        \Flarum\ExtensionManager\Apply\AutoloaderCopy::take($this->site('vendor'), rtrim($this->work(''), '/'));

        file_put_contents($files, "<?php return ['x' => __DIR__.'/../ernestdefoe/millwright/bootstrap/web-reset.php'];\n");
        exec('rm -rf '.escapeshellarg($this->work('staging/acme/p30')));
        $this->swapKilledAt('stashed', 'acme/p20');
        self::$composerFails = true;

        $this->assertSame('put back', $this->unfinished()->settle(Swapping::FORWARD));
        $this->assertSame("<?php return []; // before the swap\n", file_get_contents($files), 'the put-back left an autoloader that requires removed files');
    }

    public function test_a_swap_that_cannot_be_finished_is_put_back(): void
    {
        $before = $this->snapshot();
        exec('rm -rf '.escapeshellarg($this->work('staging/acme/p30')));

        $this->swapKilledAt('stashed', 'acme/p20');

        $this->assertSame('put back', $this->unfinished()->settle(Swapping::FORWARD));
        $this->assertSame($before, $this->snapshot(), 'the site is not back to exactly what it was');
        $this->assertSame((string) file_get_contents($this->work('composer.lock.before')), (string) file_get_contents($this->site('composer.lock')));
        $this->assertNull(Swapping::read($this->site('vendor')));
        $this->assertSame(Run::ROLLBACK, $this->storedRun()?->state);
    }

    /** Once a put-back has begun, a later recovery goes on backwards even when finishing forwards would work. */
    public function test_a_put_back_that_was_interrupted_is_resumed_backwards(): void
    {
        $before = $this->snapshot();
        $this->swapKilledAt('completed', 'acme/p20');
        Swapping::back(EnglishTranslator::make(), $this->site('vendor'));

        $this->assertSame(Swapping::BACK, Swapping::read($this->site('vendor'))['direction'] ?? null);
        $this->assertSame('put back', $this->unfinished()->settle(Swapping::BACK));
        $this->assertSame($before, $this->snapshot(), 'a put-back resumed forwards mixes the two trees');
    }

    /** Reopening the forum on new core files and an old database would hand every request to Flarum's updater. */
    public function test_a_core_swap_cut_off_before_its_database_bridge_is_put_back(): void
    {
        $this->withCore();
        $before = $this->snapshot();
        $this->swapKilledAt('completed', 'acme/p20');

        $this->assertSame('put back', $this->unfinished()->settle(Swapping::FORWARD));
        $this->assertSame($before, $this->snapshot());
    }

    /** Old core files must never be put back over a database the new core may already have migrated. */
    public function test_a_core_swap_whose_bridge_started_is_never_put_back(): void
    {
        $this->withCore();
        $this->swapKilledAt('completed', 'acme/p40');
        file_put_contents($this->work(ComposerSteps::BRIDGE_STARTED), (string) time());
        self::$composerFails = true;

        try {
            $this->unfinished()->settle(Swapping::FORWARD);

            throw new Unreached('a failed rebuild after the bridge must be reported, not undone');
        } catch (\RuntimeException) {
        }

        $this->assertSame('new acme/p1', $this->content('vendor/acme/p1'), 'files were put back over a migrated database');
        $this->assertNotNull(Swapping::read($this->site('vendor')), 'the guard must stay up');
    }

    /**
     * Killed between stashing the old core and installing the new one, core's
     * classes (the translator among them) are in no folder Composer knows.
     */
    public function test_a_swap_killed_while_core_is_out_of_vendor_is_still_settled(): void
    {
        // Core's real classes, as both versions (a linked package is never moved).
        $core = dirname(__DIR__, 4).'/framework/core/src';
        foreach ([$this->site('vendor/flarum/core'), $this->work('staging/flarum/core')] as $copy) {
            @mkdir($copy, 0775, true);
            exec('cp -R '.escapeshellarg($core).' '.escapeshellarg($copy.'/src'));
            copy(dirname($core).'/composer.json', $copy.'/composer.json');
        }
        $this->writePlan([...$this->plan(), new Change(Change::REPLACE, 'flarum/core', '2.0.0', '2.1.0')]);

        $this->swapKilledAt('stashed', 'flarum/core');
        $this->assertDirectoryDoesNotExist($this->site('vendor/flarum/core'), 'the kill was supposed to leave core out of vendor/');

        exec('php '.escapeshellarg(__DIR__.'/../fixtures/settle-without-core.php').' '.escapeshellarg($this->site('vendor')).' 2>&1', $out);

        $this->assertSame(Unfinished::AGAIN, implode("\n", $out));
        $this->assertFileExists($this->site('vendor/flarum/core/src/Locale/Translator.php'));
        $this->assertNull(Swapping::read($this->site('vendor')), 'every request would answer "stuck" until vendor/ was fixed by hand');
    }

    /**
     * The bridge's Restore failed partway and the run was recorded as failed,
     * guard up. The next request finishes the put-back; the run must then read
     * as rolled back, or PendingUndo never reverses the migrations Restore queued.
     */
    public function test_a_failed_run_whose_put_back_the_next_request_finishes_is_rolled_back(): void
    {
        $this->swapKilledAt('completed', 'acme/p40');
        $store = new RunStore(EnglishTranslator::make(), $this->site('storage/extension-manager/runs'));
        $store->save($store->load(self::RUN)->failed('could not move acme/p20 back', 'apply → swap', time(), 'failed', 'apply', ComposerSteps::SWAP));
        Swapping::back(EnglishTranslator::make(), $this->site('vendor'));

        $this->assertSame('put back', $this->unfinished()->settle(Swapping::BACK));

        $run = $this->storedRun();
        $this->assertSame(Run::ROLLBACK, $run->state);
        $this->assertSame('could not move acme/p20 back', $run->error, 'what failed is still shown');
    }

    /**
     * The queue worker died mid-swap and the redelivered job was failed
     * (StepJob::failed()): the run is FAILED with the guard up, going forward.
     * The next request finishes the swap; the run must carry on to Finishing
     * up, not stay failed for the next Start to put the old lock back over the
     * new packages.
     */
    public function test_a_failed_run_that_recovery_finishes_forwards_keeps_the_new_lock(): void
    {
        $this->swapKilledAt('installed', 'acme/p20');
        $store = new RunStore(EnglishTranslator::make(), $this->site('storage/extension-manager/runs'));
        $store->save($store->load(self::RUN)->failed('worker stopped', 'queue worker', time(), 'failed', 'apply', ComposerSteps::SWAP));
        touch($this->site('composer.lock'), time() - 600);

        $this->assertSame('finished', $this->unfinished()->settle(Swapping::FORWARD));
        $this->assertSame('new acme/p1', $this->content('vendor/acme/p1'));

        $this->assertSame(Run::RUNNING, $this->storedRun()?->state, 'left failed, its migrations never run');
        $this->assertNull($this->storedRun()?->error);

        $back = \Flarum\ExtensionManager\Work\SavedManifests::afterFailedRun($this->storedRun(), $this->work(''), $this->site(''));
        $this->assertSame([], $back, 'the old lock was put back over the new packages');
    }

    /**
     * Killed while a cross-filesystem stash deletes vendor/flarum/core file by
     * file: some of core's classes are still there (the translator's interface
     * among them), others are gone.
     */
    public function test_a_swap_killed_while_core_is_half_deleted_from_vendor_is_still_settled(): void
    {
        $core = dirname(__DIR__, 4).'/framework/core/src';
        foreach ([$this->site('vendor/flarum/core'), $this->work('staging/flarum/core')] as $copy) {
            @mkdir($copy, 0775, true);
            exec('cp -R '.escapeshellarg($core).' '.escapeshellarg($copy.'/src'));
            copy(dirname($core).'/composer.json', $copy.'/composer.json');
        }
        $this->writePlan([...$this->plan(), new Change(Change::REPLACE, 'flarum/core', '2.0.0', '2.1.0')]);
        $this->swapKilledAt('stashed', 'flarum/core');

        // The stash crossed filesystems: the trash copy is whole (its marker names
        // its source), and the delete of vendor/flarum/core was killed partway.
        // Where it stops depends on the filesystem's order: on btrfs and overlayfs
        // Console/AbstractCommand.php goes long before Locale/TranslatorInterface.php,
        // so that is the state made here, whatever this filesystem's order is.
        $trash = glob($this->site('storage/extension-manager/trash/flarum+core@*'))[0];
        $live = $this->site('vendor/flarum/core');
        file_put_contents($trash.'/'.\Flarum\ExtensionManager\Apply\Tree::COPIED, \Flarum\ExtensionManager\Apply\Tree::source($live));
        exec('cp -R '.escapeshellarg($trash).' '.escapeshellarg($live));
        @unlink($live.'/'.\Flarum\ExtensionManager\Apply\Tree::COPIED);
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($live, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach (iterator_to_array($items, false) as $item) {
            if (! str_contains($item->getPathname(), '/src/Locale')) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        $this->assertFileExists($live.'/src/Locale/TranslatorInterface.php');
        $this->assertFileDoesNotExist($live.'/src/Console/AbstractCommand.php');

        exec('php '.escapeshellarg(__DIR__.'/../fixtures/settle-without-core.php').' '.escapeshellarg($this->site('vendor')).' 2>&1', $out);

        $this->assertSame(Unfinished::AGAIN, implode("\n", $out));
        $this->assertNull(Swapping::read($this->site('vendor')));
    }

    /** Core's Translator extends symfony/translation's: a run that moves it can be killed with it stashed. */
    public function test_a_swap_killed_while_symfony_translation_is_out_of_vendor_is_still_settled(): void
    {
        $core = dirname(__DIR__, 4).'/framework/core/src';
        @mkdir($this->site('vendor/flarum/core'), 0775, true);
        exec('cp -R '.escapeshellarg($core).' '.escapeshellarg($this->site('vendor/flarum/core/src')));
        copy(dirname($core).'/composer.json', $this->site('vendor/flarum/core/composer.json'));
        $symfony = $this->symfonyTranslation();
        foreach ([$this->site('vendor/symfony'), $this->work('staging/symfony')] as $parent) {
            @mkdir($parent, 0775, true);
            exec('cp -R '.escapeshellarg($symfony).' '.escapeshellarg($parent.'/translation'));
        }
        $this->writePlan([...$this->plan(), new Change(Change::REPLACE, 'symfony/translation', 'v7.3.0', 'v7.3.1')]);

        $this->swapKilledAt('stashed', 'symfony/translation');
        $this->assertDirectoryDoesNotExist($this->site('vendor/symfony/translation'), 'the kill was supposed to leave symfony/translation out of vendor/');

        exec('php '.escapeshellarg(__DIR__.'/../fixtures/settle-without-symfony.php').' '.escapeshellarg($this->site('vendor')).' 2>&1', $out);

        $this->assertSame(Unfinished::AGAIN, implode("\n", $out));
        $this->assertNull(Swapping::read($this->site('vendor')));
    }

    private function symfonyTranslation(): string
    {
        foreach ([dirname(__DIR__, 2).'/vendor/symfony/translation', dirname(__DIR__, 4).'/vendor/symfony/translation'] as $dir) {
            if (is_dir($dir)) {
                return $dir;
            }
        }

        $this->markTestSkipped('symfony/translation is not installed beside these tests');
    }

    /**
     * Recovery finishing the put-back of a failed run: once the guard is down
     * no request enters recovery again, so the run must already read as rolled
     * back (what PendingUndo acts on) by the time the marker goes.
     */
    public function test_a_recovered_put_back_is_recorded_before_the_guard_comes_down(): void
    {
        $this->swapKilledAt('completed', 'acme/p40');
        $store = new RunStore(EnglishTranslator::make(), $this->site('storage/extension-manager/runs'));
        $store->save($store->load(self::RUN)->failed('could not move acme/p20 back', 'apply → swap', time(), 'failed', 'apply', ComposerSteps::SWAP));
        Swapping::back(EnglishTranslator::make(), $this->site('vendor'));

        $atReopen = null;
        $this->assertSame('put back', $this->unfinished(function () use (&$atReopen): void {
            $atReopen = $this->storedRun()?->state;
        })->settle(Swapping::BACK));

        $this->assertSame(Run::ROLLBACK, $atReopen, 'killed as the guard came down, the run would stay failed and PendingUndo would never reverse the queued migrations');
    }

    /** The same for a run still running, whose cut-off swap recovery puts back. */
    public function test_a_put_back_of_a_swap_that_cannot_finish_is_recorded_before_the_guard_comes_down(): void
    {
        $this->swapKilledAt('completed', 'acme/p40');
        self::$composerFails = true;

        $atReopen = null;
        $this->assertSame('put back', $this->unfinished(function () use (&$atReopen): void {
            $atReopen = $this->storedRun()?->state;
        })->settle(Swapping::FORWARD));

        $this->assertSame(Run::ROLLBACK, $atReopen);
    }

    /** put.back written, then killed before reopen() dropped stale code and the early bootstrap copy. */
    public function test_a_put_back_killed_before_reopening_still_reopens(): void
    {
        $this->swapKilledAt('completed', 'acme/p40');
        Swapping::back(EnglishTranslator::make(), $this->site('vendor'));
        file_put_contents($this->work(SwapFinisher::PUT_BACK), '');
        file_put_contents($this->site('vendor/'.Swapper::EARLY_COPY), '<?php');

        $this->assertSame('put back', $this->unfinished()->settle(Swapping::BACK));

        $this->assertNull(Swapping::read($this->site('vendor')));
        $this->assertFileDoesNotExist($this->site('vendor/'.Swapper::EARLY_COPY), 'reopen() never ran: no stale-code reset, the early copy is left behind');
    }

    public function test_without_its_plan_the_guard_stays_up(): void
    {
        unlink($this->work('plan.json'));

        $this->assertSame(Unfinished::STUCK, Unfinished::respond($this->site('vendor'), [], fn () => $this->unfinished()));
        $this->assertNotNull(Swapping::read($this->site('vendor')));
    }

    public function test_a_swap_in_progress_answers_updating(): void
    {
        $lock = $this->site('storage/extension-manager/locks/'.self::RUN.'.lock');
        @mkdir(dirname($lock), 0775, true);
        exec('php -r '.escapeshellarg('$h = fopen("'.$lock.'", "c"); flock($h, LOCK_EX); sleep(3);').' > /dev/null 2>&1 &');
        usleep(500_000);

        $this->assertSame(Unfinished::UPDATING, Unfinished::respond($this->site('vendor'), [], fn () => $this->unfinished()));
        $this->assertSame([], self::$composerCalls);
    }

    /** Only Flarum's genuine updater, with the live token, may boot during a swap. */
    public function test_only_the_live_updater_token_passes_the_guard(): void
    {
        $token = UpdaterToken::issue($this->site('storage'));
        $post = ['REQUEST_METHOD' => 'POST', UpdaterToken::SERVER_KEY => $token];

        $this->assertSame(Unfinished::PASS, Unfinished::respond($this->site('vendor'), $post, fn () => $this->unfinished()));
        $this->assertNotSame(Unfinished::PASS, Unfinished::respond($this->site('vendor'), [UpdaterToken::SERVER_KEY => 'guessed'] + $post, fn () => $this->unfinished()));
    }

    public function test_the_page_asked_for_again_is_never_another_origin(): void
    {
        $this->assertSame('/d/12-hello?near=3', Unfinished::target(['REQUEST_URI' => '/d/12-hello?near=3']));
        $this->assertSame('/', Unfinished::target(['REQUEST_URI' => '//evil.example/']));
        $this->assertSame('/', Unfinished::target(['REQUEST_URI' => 'https://evil.example/']));
        $this->assertSame('/', Unfinished::target(['REQUEST_URI' => '/\\evil.example/']));
    }

    /** Flarum's app.request sends no JSON Accept header (core passes its own deserialize). */
    public function test_flarum_api_requests_get_json(): void
    {
        $this->assertTrue(Unfinished::wantsJson(['REQUEST_URI' => '/api/extension-manager/step', 'HTTP_ACCEPT' => '*/*']));
        $this->assertTrue(Unfinished::wantsJson(['REQUEST_URI' => '/forum/api/extension-manager/step']));
        $this->assertTrue(Unfinished::wantsJson(['REQUEST_URI' => '/admin', 'HTTP_X_CSRF_TOKEN' => 'x']));
        $this->assertFalse(Unfinished::wantsJson(['REQUEST_URI' => '/d/1-apiary', 'HTTP_ACCEPT' => 'text/html']));
    }

    public function test_swapping_again_skips_what_the_journal_says_is_done(): void
    {
        $this->swapKilledAt('completed', 'acme/p5');

        (new Swapper(EnglishTranslator::make(), $this->applier(), $this->site('vendor')))->swapAll($this->plan());

        $this->assertSame('old acme/p5', trim((string) file_get_contents($this->site('storage/extension-manager/trash/acme+p5@1.0.0/file.txt'))));
        $this->assertDirectoryDoesNotExist($this->site('storage/extension-manager/trash/acme+p5@1.0.0.superseded'));
        $this->assertSame('new acme/p40', $this->content('vendor/acme/p40'));
    }

    /** Composer requires these before the early bootstrap: none may point into a package mid-swap. */
    public function test_a_swap_withdraws_its_packages_autoload_files_first(): void
    {
        file_put_contents($this->site('vendor/composer/autoload_files.php'), "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n    '0123456789abcdef0123456789abcdef' => \$vendorDir . '/acme/p3/src/Deep.php',\n);\n");

        (new Swapper(EnglishTranslator::make(), $this->applier(), $this->site('vendor')))->swapAll($this->plan());

        $this->assertStringNotContainsString('/acme/p3/', (string) file_get_contents($this->site('vendor/composer/autoload_files.php')));
    }

    /** Registered, the rebuild has written the entries back: a put-back withdraws them again before it moves anything. */
    public function test_a_put_back_withdraws_the_autoload_files_the_rebuild_wrote(): void
    {
        $this->swapKilledAt('completed', 'acme/p40');
        file_put_contents($this->site('vendor/composer/autoload_files.php'), "<?php\n\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\n\nreturn array(\n    '0123456789abcdef0123456789abcdef' => \$vendorDir . '/acme/p3/src/Deep.php',\n);\n");

        $this->finisher()->putBack($this->plan());

        $this->assertStringNotContainsString('/acme/p3/', (string) file_get_contents($this->site('vendor/composer/autoload_files.php')), 'a request between two moves would require a file that is away');
    }

    /**
     * The bootstrap saw the marker, another request settled it before this one
     * got here: this process still holds the class map from before the rebuild.
     */
    public function test_a_marker_settled_by_another_request_sends_this_one_round_again(): void
    {
        Swapping::end(EnglishTranslator::make(), $this->site('vendor'));

        $this->assertSame(Unfinished::AGAIN, Unfinished::respond($this->site('vendor'), [], fn () => $this->unfinished()));
        $this->assertSame('old acme/p1', $this->content('vendor/acme/p1'));
    }

    /**
     * A refused Restore leaves the marker `forward` (it refuses before the first
     * file moves), and the next request finishes forwards: it never puts the old
     * core over the migrated database.
     */
    public function test_the_next_request_after_a_refused_restore_keeps_the_new_core(): void
    {
        $this->withCore();
        $plan = array_map(fn ($r) => Change::fromArray($r), json_decode((string) file_get_contents($this->work('plan.json')), true)['changes']);
        Swapping::begin(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN);

        try {
            $this->finisher()->finishOrPutBack($plan, function (): string {
                // A bridge that migrated, and whose Restore then refused.
                file_put_contents($this->work(SwapFinisher::BRIDGE_STARTED), (string) time());

                throw new \Flarum\ExtensionManager\Exception\RefusedException('Nothing was undone: irreversible migration', 'irreversible_migration', 409);
            });
        } catch (\Flarum\ExtensionManager\Exception\RefusedException) {
        }
        $this->assertSame(Swapping::FORWARD, Swapping::read($this->site('vendor'))['direction'] ?? null, 'the guard must stay up, pointing forwards');

        // The next web request (bootstrap/web-reset.php -> Unfinished::honour -> respond).
        Unfinished::respond($this->site('vendor'), ['REQUEST_METHOD' => 'GET'], fn () => $this->unfinished());

        $this->assertSame('new flarum/core', $this->content('vendor/flarum/core'), 'the next request put the old core back over the migrated database');
    }

    /** A failure recorded for an earlier swap is cleared when a new one begins. */
    public function test_a_new_swap_is_not_held_back_by_an_earlier_swaps_failure(): void
    {
        // An earlier swap could be neither finished nor put back; the admin then cleared it.
        Swapping::begin(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), 'earlier');
        Swapping::failed($this->site('vendor'), $this->site('storage'));
        Swapping::end(EnglishTranslator::make(), $this->site('vendor'));

        // A new update starts within the minute; its step is not running (no lock held).
        Swapping::begin(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN);
        $answer = Unfinished::respond($this->site('vendor'), ['REQUEST_METHOD' => 'GET'], fn () => $this->unfinished());

        $this->assertNotSame(Unfinished::STUCK, $answer, 'the new swap is reported stuck because of the previous one');
    }

    /** Another account can write the shared temporary folder: its flag counts only when storage/ cannot be written. */
    public function test_a_failed_flag_in_the_temporary_folder_is_ignored_while_storage_is_writable(): void
    {
        $temp = rtrim(sys_get_temp_dir(), '/').'/extension-manager-swap-'.md5($this->site('vendor')).'.failed';
        touch($temp);

        try {
            $this->assertFalse(Swapping::failedRecently($this->site('vendor'), $this->site('storage')));
        } finally {
            @unlink($temp);
        }
    }

    /** The web server could not write storage/ and left its flag in the temporary folder; a swap started from the CLI clears it too. */
    public function test_a_new_swap_clears_a_failed_flag_left_in_the_temporary_folder(): void
    {
        $temp = rtrim(sys_get_temp_dir(), '/').'/extension-manager-swap-'.md5($this->site('vendor')).'.failed';
        touch($temp);

        try {
            Swapping::begin(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN);

            $this->assertFileDoesNotExist($temp);
        } finally {
            @unlink($temp);
        }
    }

    public function test_a_failed_flag_dated_in_the_future_is_not_recent(): void
    {
        Swapping::failed($this->site('vendor'), $this->site('storage'));
        touch($this->site('storage/extension-manager/swap.failed'), time() + 86400);

        $this->assertFalse(Swapping::failedRecently($this->site('vendor'), $this->site('storage')), 'a flag ahead of the clock would never expire');
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(fn (int $i) => "acme/p$i", range(1, self::COUNT));
    }

    /** @return list<Change> */
    private function plan(): array
    {
        return array_map(fn (string $n) => new Change(Change::REPLACE, $n, '1.0.0', '2.0.0'), $this->names());
    }

    /** @param list<Change> $plan */
    private function writePlan(array $plan): void
    {
        file_put_contents($this->work('plan.json'), json_encode(['changes' => array_map(fn (Change $c) => $c->toArray(), $plan)]));
    }

    /** The plan moves flarum/core too (staged and installed like the others). */
    private function withCore(): void
    {
        $this->tree($this->site('vendor/flarum/core'), 'old flarum/core');
        $this->tree($this->work('staging/flarum/core'), 'new flarum/core');
        $this->writePlan([...$this->plan(), new Change(Change::REPLACE, 'flarum/core', '2.0.0', '2.1.0')]);
    }

    private function swapKilledAt(string $killAt, string $package): int
    {
        $plan = json_decode((string) file_get_contents($this->work('plan.json')), true)['changes'];
        $cmd = sprintf(
            'exec php %s %s %s %s %s %s %s %s 2>/dev/null',
            escapeshellarg(__DIR__.'/../fixtures/crash-apply.php'),
            escapeshellarg($this->site('vendor')),
            escapeshellarg($this->work('staging')),
            escapeshellarg($this->site('storage/extension-manager/trash')),
            escapeshellarg($this->work('journal.jsonl')),
            escapeshellarg((string) json_encode(array_map(fn (Change $c) => $c->toArray(), Swapper::order(array_map(fn ($r) => Change::fromArray($r), $plan))))),
            escapeshellarg($killAt),
            escapeshellarg($package)
        );

        exec($cmd, $out, $exit);

        return $exit;
    }

    /** @param \Closure():void|null $reopening called as the forum reopens, before the guard comes down */
    private function unfinished(?\Closure $reopening = null): Unfinished
    {
        return new class(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN, $reopening) extends Unfinished {
            public function __construct(\Flarum\Locale\TranslatorInterface $translator, string $vendorDir, string $storagePath, string $runId, private ?\Closure $reopening = null)
            {
                parent::__construct($translator, $vendorDir, $storagePath, $runId);
            }

            protected function finisher(\Flarum\ExtensionManager\Work\WorkDir $work): SwapFinisher
            {
                $finisher = parent::finisher($work);

                if ($this->reopening !== null) {
                    (new \ReflectionProperty(SwapFinisher::class, 'dropStaleCode'))->setValue($finisher, $this->reopening);
                }

                return $finisher;
            }

            protected function composer(string $base): ComposerRunner
            {
                return new class(EnglishTranslator::make(), $base) extends ComposerRunner {
                    public function inProcess(): bool
                    {
                        return false;
                    }

                    public function run(array $args, int $timeout = 600): array
                    {
                        SwapTest::$composerCalls[] = $args;

                        return SwapTest::$composerFails ? ['code' => 1, 'output' => 'failed'] : ['code' => 0, 'output' => 'Nothing to install, update or remove'];
                    }
                };
            }
        };
    }

    private function finisher(): SwapFinisher
    {
        $journal = $this->journal();
        $composer = new class(EnglishTranslator::make(), $this->site('')) extends ComposerRunner {
            public function inProcess(): bool
            {
                return false;
            }

            public function run(array $args, int $timeout = 600): array
            {
                SwapTest::$composerCalls[] = $args;

                return ['code' => 0, 'output' => 'Nothing to install, update or remove'];
            }
        };

        return new SwapFinisher(
            EnglishTranslator::make(),
            new Swapper(EnglishTranslator::make(), $this->applier(), $this->site('vendor')),
            new Registrar(EnglishTranslator::make(), $this->site(''), $this->work(''), $composer),
            new Rollback(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage/extension-manager/trash'), $journal, $this->site(''), $this->work('')),
            $this->site('vendor'),
            rtrim($this->work(''), '/'),
        );
    }

    private function storedRun(): ?Run
    {
        return (new RunStore(EnglishTranslator::make(), $this->site('storage/extension-manager/runs')))->load(self::RUN);
    }

    private function applier(): Applier
    {
        return new Applier(EnglishTranslator::make(), $this->site('vendor'), $this->work('staging'), $this->site('storage/extension-manager/trash'), $this->journal());
    }

    private function journal(): Journal
    {
        return new Journal(EnglishTranslator::make(), $this->work('journal.jsonl'));
    }

    private function site(string $path): string
    {
        return $this->root.'/site/'.$path;
    }

    private function work(string $path): string
    {
        return $this->site('storage/extension-manager/runs/'.self::RUN.'/'.$path);
    }

    private function tree(string $dir, string $content): void
    {
        @mkdir($dir.'/src', 0775, true);
        file_put_contents($dir.'/file.txt', $content);
        file_put_contents($dir.'/src/Deep.php', "<?php // $content");
    }

    private function content(string $path): string
    {
        return trim((string) @file_get_contents($this->site($path).'/file.txt'));
    }

    /** @return array<string,string> every package file under vendor/, by path */
    private function snapshot(): array
    {
        $files = [];
        foreach (['acme', 'flarum'] as $top) {
            $dir = $this->site("vendor/$top");
            if (! is_dir($dir)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $item) {
                if ($item->isFile()) {
                    $files[substr($item->getPathname(), strlen($this->site('vendor')))] = (string) file_get_contents($item->getPathname());
                }
            }
        }
        ksort($files);

        return $files;
    }
}
