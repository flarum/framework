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

    public function test_nothing_happens_when_no_swap_is_unfinished(): void
    {
        Swapping::end(EnglishTranslator::make(), $this->site('vendor'));

        $this->assertSame(Unfinished::PASS, Unfinished::respond($this->site('vendor'), [], fn () => $this->unfinished()));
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
