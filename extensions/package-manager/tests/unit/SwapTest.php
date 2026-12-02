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
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\Unfinished;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An update stopped partway through swapping its files must never leave the site
 * with vendor/ ahead of its autoloader (two live forums, 2026-12-01/02).
 *
 * Forty packages, as on one of them, and a real SIGKILL partway through them (the
 * same harness as CrashRecoveryTest), then the start of the next web request
 * (Run\Unfinished) settling it: every package swapped and Composer's record and
 * autoloader rebuilt for all of them, or every package put back and the
 * autoloader rebuilt for the old ones.
 */
class SwapTest extends TestCase
{
    private const COUNT = 40;

    private const RUN = 'r20261202-000000-abcdef';

    private string $root;

    /** @var list<list<string>> what the fake Composer was asked to do */
    public static array $composerCalls = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/mw-swap-'.bin2hex(random_bytes(4));
        self::$composerCalls = [];

        $old = $new = [];
        for ($i = 1; $i <= self::COUNT; $i++) {
            $old["acme/p$i"] = "old p$i";
            $new["acme/p$i"] = "new p$i";
        }

        foreach ($old as $name => $content) {
            $this->tree($this->site('vendor/'.$name), $content);
            $this->tree($this->work('staging/'.$name), $new[$name]);
        }

        @mkdir($this->site('vendor/composer'), 0775, true);
        file_put_contents($this->site('vendor/composer/installed.json'), json_encode(['packages' => []]));
        file_put_contents($this->site('composer.json'), '{"require":{}}');
        file_put_contents($this->site('composer.lock'), json_encode(['packages' => array_map(fn ($n) => ['name' => $n, 'version' => '2.0.0'], array_keys($new))]));
        file_put_contents($this->work('composer.json.before'), '{"require":{}}');
        file_put_contents($this->work('composer.lock.before'), json_encode(['packages' => array_map(fn ($n) => ['name' => $n, 'version' => '1.0.0'], array_keys($old))]));
        file_put_contents($this->work('plan.json'), json_encode(['changes' => array_map(fn (Change $c) => $c->toArray(), $this->plan())]));

        $store = new RunStore(EnglishTranslator::make(), $this->site('storage/extension-manager/runs'));
        $store->save(Run::start(self::RUN, time())->enteredPhase('apply', time())->withItems(['put the new files in place'], time()));

        Swapping::begin(EnglishTranslator::make(), $this->site('storage'), self::RUN);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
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
        $this->assertSame('old p30', $this->content('vendor/acme/p30'), 'the kill was supposed to leave later packages untouched');

        $this->assertSame('finished', $this->unfinished()->settle());

        for ($i = 1; $i <= self::COUNT; $i++) {
            $this->assertSame("new p$i", $this->content("vendor/acme/p$i"), "acme/p$i was not swapped");
            $this->assertSame("old p$i", trim((string) @file_get_contents($this->site("storage/extension-manager/trash/acme+p$i@1.0.0/file.txt"))), "acme/p$i's old copy is not in the trash");
        }

        // Every swapped package is in the record the autoloader is built from.
        $record = json_decode((string) file_get_contents($this->site('vendor/composer/installed.json')), true);
        $this->assertCount(self::COUNT, $record['packages']);
        $this->assertContains(['install', '--no-scripts'], self::$composerCalls, 'the autoloader was not rebuilt');
        $this->assertNull(Swapping::runId($this->site('storage')), 'the site would keep answering "being updated"');
        $this->assertFileExists($this->work('registered'));
    }

    public function test_a_swap_that_cannot_be_finished_is_put_back(): void
    {
        $before = $this->snapshot();
        exec('rm -rf '.escapeshellarg($this->work('staging/acme/p30')));   // its download is gone

        $this->swapKilledAt('stashed', 'acme/p20');

        $this->assertSame('put back', $this->unfinished()->settle());

        $this->assertSame($before, $this->snapshot(), 'the site is not back to exactly what it was');
        $this->assertSame((string) file_get_contents($this->work('composer.lock.before')), (string) file_get_contents($this->site('composer.lock')));
        $this->assertContains(['install', '--no-scripts'], self::$composerCalls, 'the autoloader was not rebuilt for the old packages');
        $this->assertNull(Swapping::runId($this->site('storage')));

        $run = (new RunStore(EnglishTranslator::make(), $this->site('storage/extension-manager/runs')))->load(self::RUN);
        $this->assertSame(Run::ROLLBACK, $run?->state, 'the run does not say it was undone');
    }

    public function test_swapping_again_skips_what_the_journal_says_is_done(): void
    {
        $this->swapKilledAt('completed', 'acme/p5');

        // p5 is in place and recorded: swapping it again would put the NEW p5 in the trash as the old one.
        (new Swapper(EnglishTranslator::make(), $this->applier(), $this->site('vendor')))->swapAll($this->plan());

        $this->assertSame('old p5', trim((string) file_get_contents($this->site('storage/extension-manager/trash/acme+p5@1.0.0/file.txt'))));
        $this->assertDirectoryDoesNotExist($this->site('storage/extension-manager/trash/acme+p5@1.0.0.superseded'));
        $this->assertSame('new p40', $this->content('vendor/acme/p40'));
    }

    public function test_nothing_happens_when_no_swap_is_unfinished(): void
    {
        Swapping::end($this->site('storage'));

        Unfinished::honour($this->site('vendor'), $this->site('storage'));   // would exit() if it acted

        $this->assertSame('old p1', $this->content('vendor/acme/p1'));
        $this->assertSame([], self::$composerCalls);
    }

    /** @return list<Change> */
    private function plan(): array
    {
        $plan = [];
        for ($i = 1; $i <= self::COUNT; $i++) {
            $plan[] = new Change(Change::REPLACE, "acme/p$i", '1.0.0', '2.0.0');
        }

        return $plan;
    }

    private function swapKilledAt(string $killAt, string $package): int
    {
        $cmd = sprintf(
            'exec php %s %s %s %s %s %s %s %s 2>/dev/null',
            escapeshellarg(__DIR__.'/../fixtures/crash-apply.php'),
            escapeshellarg($this->site('vendor')),
            escapeshellarg($this->work('staging')),
            escapeshellarg($this->site('storage/extension-manager/trash')),
            escapeshellarg($this->work('journal.jsonl')),
            escapeshellarg((string) json_encode(array_map(fn (Change $c) => $c->toArray(), Swapper::order($this->plan())))),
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

                        return ['code' => 0, 'output' => 'Nothing to install, update or remove'];
                    }
                };
            }
        };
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

    /** @return array<string,string> every file under vendor/acme, by path */
    private function snapshot(): array
    {
        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site('vendor/acme'), \FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item->isFile()) {
                $files[substr($item->getPathname(), strlen($this->site('vendor/acme')))] = (string) file_get_contents($item->getPathname());
            }
        }

        ksort($files);

        return $files;
    }
}
