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
     * Review of #5659: the apply item ran again after a recovery (or after a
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

    /** Review of #5659: once the core bridge has started, a failure after it never puts the old files back. */
    public function test_a_failure_after_the_core_bridge_started_never_puts_files_back(): void
    {
        $this->withCore();
        $plan = array_map(fn ($r) => Change::fromArray($r), json_decode((string) file_get_contents($this->work('plan.json')), true)['changes']);

        try {
            $this->finisher()->finishOrPutBack($plan, function (): string {
                file_put_contents($this->work(SwapFinisher::BRIDGE_STARTED), (string) time());

                throw new \RuntimeException('the migration ran and then the restore refused');
            });
            $this->fail('the failure must be reported');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('restore refused', $e->getMessage());
        }

        $this->assertSame('new flarum/core', $this->content('vendor/flarum/core'), 'old core files went back over a migrated database');
        $this->assertNotNull(Swapping::read($this->site('vendor')), 'the guard must stay up so the next request finishes forwards');
    }

    /** Review of #5659: a finished put-back cut off before the guard came down is never finished forwards. */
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
     * Review of #5659: a swap that replaces the Extension Manager itself leaves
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
            $this->fail('a failed rebuild after the bridge must be reported, not undone');
        } catch (\RuntimeException) {
        }

        $this->assertSame('new acme/p1', $this->content('vendor/acme/p1'), 'files were put back over a migrated database');
        $this->assertNotNull(Swapping::read($this->site('vendor')), 'the guard must stay up');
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

    private function unfinished(): Unfinished
    {
        return new class(EnglishTranslator::make(), $this->site('vendor'), $this->site('storage'), self::RUN) extends Unfinished {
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
