<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Rollback;
use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The safety case. If these fail, the Extension Manager has no reason to exist.
 *
 * The claim being tested: kill an update at ANY point and the site is still intact, and can still be put back
 * exactly as it was. Not "usually recoverable with ssh" — recoverable by
 * replaying a file.
 *
 * Each case kills a real subprocess with SIGKILL at a named step. An exception
 * would be a weaker test: it unwinds the stack and runs destructors, which a
 * host killing an overrunning request does not.
 */
final class CrashRecoveryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/extension-manager-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->root);
    }

    /**
     * Every step an apply passes through. Killing at each one covers the whole
     * sequence: before anything is touched, after the old version is stashed but
     * before the new one lands (the only moment the package is absent), after it
     * lands but before the journal says so, and after the record is complete.
     */
    public static function killPoints(): array
    {
        return [
            'before any filesystem change' => ['journalled'],
            'old version stashed, new one not yet in place' => ['stashed'],
            'new version in place, journal not yet marked done' => ['installed'],
            'change fully recorded' => ['completed'],
        ];
    }

    #[DataProvider('killPoints')]
    public function test_an_apply_killed_at_any_step_rolls_back_to_exactly_the_original_tree(string $killAt): void
    {
        $this->seedVendor(['acme/widget' => 'OLD widget v1', 'acme/gadget' => 'gadget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);

        $before = $this->snapshot($this->dir('vendor'));

        $exit = $this->runApply([
            (new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray(),
        ], $killAt);

        $this->assertNotSame(0, $exit, 'the harness was supposed to be killed, not to finish');

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame(
            $before,
            $this->snapshot($this->dir('vendor')),
            "rollback after a kill at '$killAt' did not restore the original tree"
        );
    }

    #[DataProvider('killPoints')]
    public function test_an_added_package_killed_at_any_step_is_rolled_back_out(string $killAt): void
    {
        $this->seedVendor(['acme/gadget' => 'gadget v1']);
        $this->seedStaging(['acme/newthing' => 'brand new']);

        $before = $this->snapshot($this->dir('vendor'));

        $this->runApply([
            (new Change(Change::ADD, 'acme/newthing', null, '1.0.0'))->toArray(),
        ], $killAt);

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame(
            $before,
            $this->snapshot($this->dir('vendor')),
            "rollback after a kill at '$killAt' left the added package behind"
        );
    }

    #[DataProvider('killPoints')]
    public function test_a_replacement_killed_at_any_step_resumes_forward_and_can_still_be_rolled_back(string $killAt): void
    {
        // flarum/framework#5357: resuming after the swap took the new version
        // for the old one, deleted the only copy of the old one, and then
        // failed with "Nothing staged". For flarum/core that is a dead site.
        // The kill at 'completed' is the window that matters most: the change
        // is recorded, but the step driver has not saved its progress, which
        // is where autoload pruning and core's database update happen.
        $this->seedVendor(['acme/widget' => 'OLD widget v1', 'acme/gadget' => 'gadget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);
        $before = $this->snapshot($this->dir('vendor'));
        $changes = [(new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray()];

        $this->assertNotSame(0, $this->runApply($changes, $killAt, mode: 'steps'), 'the harness was supposed to be killed');
        $this->assertSame(0, $this->runApply($changes, 'never', mode: 'steps'), "the resume after a kill at '$killAt' failed");

        $this->assertSame('NEW widget v2', $this->read('vendor/acme/widget/file.txt'));
        $this->assertSame('OLD widget v1', $this->read('trash/acme+widget@1.0.0/file.txt'), 'the old version is no longer kept');
        $this->assertTrue($this->journal()->isComplete());
        $this->assertCount(1, $this->journal()->entries(), 'the resume recorded the same change twice');

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame($before, $this->snapshot($this->dir('vendor')));
    }

    /**
     * A metapackage Composer installed has no folder in vendor/, so there is no
     * old copy: undoing its update takes out what the update put there.
     */
    #[DataProvider('killPoints')]
    public function test_a_replaced_package_that_had_no_folder_is_rolled_back_to_none(string $killAt): void
    {
        $this->seedVendor(['acme/gadget' => 'gadget v1']);
        $this->seedStaging(['acme/meta' => 'meta v2']);
        $before = $this->snapshot($this->dir('vendor'));
        $changes = [(new Change(Change::REPLACE, 'acme/meta', '1.0.0', '2.0.0'))->toArray()];

        $this->assertNotSame(0, $this->runApply($changes, $killAt, mode: 'steps'), 'the harness was supposed to be killed');

        if ($killAt !== 'journalled') {
            $this->assertSame(0, $this->runApply($changes, 'never', mode: 'steps'), "the resume after a kill at '$killAt' failed");
            $this->assertSame('meta v2', $this->read('vendor/acme/meta/file.txt'));
        }

        $rollback = new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal());
        $rollback->refuseUnlessPossible(false);
        $rollback->run();

        $this->assertSame($before, $this->snapshot($this->dir('vendor')));
    }

    #[DataProvider('killPoints')]
    public function test_an_added_package_killed_at_any_step_resumes_forward(string $killAt): void
    {
        $this->seedVendor(['acme/gadget' => 'gadget v1']);
        $this->seedStaging(['acme/newthing' => 'brand new']);
        $before = $this->snapshot($this->dir('vendor'));
        $changes = [(new Change(Change::ADD, 'acme/newthing', null, '1.0.0'))->toArray()];

        $this->runApply($changes, $killAt, mode: 'steps');
        $this->assertSame(0, $this->runApply($changes, 'never', mode: 'steps'), "the resume after a kill at '$killAt' failed");

        $this->assertSame('brand new', $this->read('vendor/acme/newthing/file.txt'));
        $this->assertTrue($this->journal()->isComplete());

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame($before, $this->snapshot($this->dir('vendor')));
    }

    public function test_a_stash_already_holding_the_name_is_moved_aside_never_deleted(): void
    {
        $this->seedVendor(['acme/widget' => 'OLD widget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);
        $this->writeTree($this->dir('trash').'/acme+widget@1.0.0', 'something already here');

        $this->assertSame(0, $this->runApply([(new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray()], 'never', mode: 'steps'));

        $kept = glob($this->dir('trash').'/acme+widget@1.0.0.earlier-*') ?: [];
        $this->assertCount(1, $kept);
        $this->assertSame('something already here', trim((string) file_get_contents($kept[0].'/file.txt')));
        $this->assertSame('OLD widget v1', $this->read('trash/acme+widget@1.0.0/file.txt'));
    }

    #[TestWith([''])]
    #[TestWith(['/seen/from/a/chroot/staging/acme/widget'])]
    public function test_a_cross_device_install_killed_while_deleting_its_source_is_finished_on_resume(string $source): void
    {
        // The whole copy, marker inside, was in
        // vendor/ but staging was half deleted. The resume stashed the NEW
        // version under the old one's stash name, and rollback restored it.
        $this->seedVendor(['acme/widget' => 'NEW widget v2']);
        file_put_contents($this->dir('vendor').'/acme/widget/'.Tree::COPIED, $source);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);
        unlink($this->dir('staging').'/acme/widget/file.txt');
        $this->writeTree($this->dir('trash').'/acme+widget@1.0.0', 'OLD widget v1');
        $change = new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0');
        $this->journal()->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]);

        $this->assertSame(0, $this->runApply([$change->toArray()], 'never', mode: 'steps'));

        $this->assertSame('NEW widget v2', $this->read('vendor/acme/widget/file.txt'));
        $this->assertFileDoesNotExist($this->dir('vendor').'/acme/widget/'.Tree::COPIED);
        $this->assertDirectoryDoesNotExist($this->dir('staging').'/acme/widget');
        $this->assertSame('OLD widget v1', $this->read('trash/acme+widget@1.0.0/file.txt'));
        $this->assertTrue($this->journal()->isComplete());

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame('OLD widget v1', $this->read('vendor/acme/widget/file.txt'));
    }

    /** A put-back's copy into vendor/ is whole once it carries the marker; what is left of its source in the trash is not. */
    public function test_a_put_back_resumed_after_a_cross_filesystem_copy_keeps_the_whole_copy(): void
    {
        $root = $this->root;
        mkdir("$root/vendor/acme", 0775, true);
        mkdir("$root/trash", 0775, true);
        $change = new Change(Change::REPLACE, 'acme/p', '1.0.0', '2.0.0');
        $journal = new Journal(EnglishTranslator::make(), "$root/journal.jsonl");
        $journal->complete($journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]));

        // The copy into vendor/ is whole; the process died while deleting the trash source.
        $live = "$root/vendor/acme/p";
        $stash = "$root/trash/".$change->trashName();
        mkdir($live, 0775, true);
        foreach (['a.php', 'b.php', 'c.php'] as $f) {
            file_put_contents("$live/$f", "old $f");
        }
        touch("$live/".Tree::COPIED);
        mkdir($stash, 0775, true);
        mkdir($stash.'.rolledback');
        file_put_contents("$stash/c.php", 'old c.php');

        (new Rollback(EnglishTranslator::make(), "$root/vendor", "$root/trash", $journal))->run();

        $this->assertSame(['a.php', 'b.php', 'c.php'], array_values(array_diff(scandir($live) ?: [], ['.', '..'])));
        $this->assertDirectoryDoesNotExist($stash, 'what was left of the source is deleted, as the move would have');
    }

    /** The marker names the copy's source: a new version still finishing its own move in is not the put-back's copy. */
    public function test_a_put_back_never_takes_a_forward_copy_for_its_own(): void
    {
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);
        $this->writeTree($this->dir('trash').'/acme+widget@1.0.0', 'OLD widget v1');
        $change = new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0');
        $journal = $this->journal();
        $journal->complete($journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]));

        // The new version copied in across filesystems, killed while deleting staging.
        $this->seedVendor(['acme/widget' => 'NEW widget v2']);
        unlink($this->dir('staging').'/acme/widget/file.txt');
        file_put_contents($this->dir('vendor').'/acme/widget/'.Tree::COPIED, Tree::source($this->dir('staging').'/acme/widget'));

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $journal))->run();

        $this->assertSame('OLD widget v1', $this->read('vendor/acme/widget/file.txt'), 'the old version was deleted as if it were the half-moved source');
    }

    public function test_a_completed_apply_actually_changed_the_tree(): void
    {
        // The counterpart to the tests above: prove the thing does its job when
        // it is not interrupted, or they would all pass on a no-op.
        $this->seedVendor(['acme/widget' => 'OLD widget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);

        $exit = $this->runApply([
            (new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray(),
        ], 'never');

        $this->assertSame(0, $exit);
        $this->assertSame('NEW widget v2', $this->read('vendor/acme/widget/file.txt'));
        $this->assertTrue($this->journal()->isComplete());
    }

    public function test_rollback_after_a_finished_apply_returns_the_old_version(): void
    {
        $this->seedVendor(['acme/widget' => 'OLD widget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);
        $before = $this->snapshot($this->dir('vendor'));

        $this->runApply([
            (new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray(),
        ], 'never');

        $this->assertSame('NEW widget v2', $this->read('vendor/acme/widget/file.txt'));

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame($before, $this->snapshot($this->dir('vendor')));
    }

    public function test_a_kill_partway_through_a_multi_package_apply_rolls_back_all_of_it(): void
    {
        // The realistic shape of a core update: several packages, and the
        // process dies in the middle of the run rather than the middle of a step.
        $this->seedVendor([
            'acme/one' => 'one v1',
            'acme/two' => 'two v1',
            'acme/three' => 'three v1',
        ]);
        $this->seedStaging([
            'acme/one' => 'one v2',
            'acme/two' => 'two v2',
            'acme/three' => 'three v2',
        ]);

        $before = $this->snapshot($this->dir('vendor'));

        // Killed at the second package's stash — one change fully done, one
        // half done, one never started.
        $this->runApply([
            (new Change(Change::REPLACE, 'acme/one', '1', '2'))->toArray(),
            (new Change(Change::REPLACE, 'acme/two', '1', '2'))->toArray(),
            (new Change(Change::REPLACE, 'acme/three', '1', '2'))->toArray(),
        ], 'stashed', killOnPackage: 'acme/two');

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame($before, $this->snapshot($this->dir('vendor')));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function runApply(array $changes, string $killAt, ?string $killOnPackage = null, string $mode = 'apply'): int
    {
        $harness = __DIR__.'/../fixtures/crash-apply.php';

        // `exec` so the shell replaces itself with PHP rather than supervising
        // it — otherwise it reports every SIGKILL as "Killed: 9" on the test
        // runner's stderr and buries real failures in noise.
        $cmd = sprintf(
            'exec php %s %s %s %s %s %s %s %s %s 2>/dev/null',
            escapeshellarg($harness),
            escapeshellarg($this->dir('vendor')),
            escapeshellarg($this->dir('staging')),
            escapeshellarg($this->dir('trash')),
            escapeshellarg($this->dir('journal.jsonl')),
            escapeshellarg(json_encode($changes)),
            escapeshellarg($killAt),
            escapeshellarg((string) $killOnPackage),
            escapeshellarg($mode)
        );

        exec($cmd, $out, $exit);

        return $exit;
    }

    private function journal(): Journal
    {
        return new Journal(EnglishTranslator::make(), $this->dir('journal.jsonl'));
    }

    private function dir(string $name): string
    {
        return $this->root.'/'.$name;
    }

    /** @param array<string,string> $packages */
    private function seedVendor(array $packages): void
    {
        foreach ($packages as $name => $content) {
            $this->writeTree($this->dir('vendor').'/'.$name, $content);
        }
    }

    /** @param array<string,string> $packages */
    private function seedStaging(array $packages): void
    {
        foreach ($packages as $name => $content) {
            $this->writeTree($this->dir('staging').'/'.$name, $content);
        }
    }

    private function writeTree(string $dir, string $content): void
    {
        mkdir($dir.'/src', 0775, true);
        file_put_contents($dir.'/file.txt', $content);
        file_put_contents($dir.'/src/Deep.php', "<?php // $content");
    }

    private function read(string $relative): string
    {
        return trim((string) @file_get_contents($this->root.'/'.$relative));
    }

    /**
     * Path => content for every file under a directory, sorted.
     *
     * Comparing this before and after is the strongest available statement of
     * "the tree is exactly as it was" — not merely that the right directories
     * exist, but that nothing inside them changed.
     *
     * @return array<string,string>
     */
    private function snapshot(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $files = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($items as $item) {
            if ($item->isFile()) {
                $rel = substr($item->getPathname(), strlen($dir) + 1);
                $files[$rel] = (string) file_get_contents($item->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    private function rmrf(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }

    /**
     * 2.1.0-beta.1 to 3 wrote an empty copy marker on forward copies from
     * staging. Killed while deleting staging, the new version in vendor/
     * carries one; a put-back must not read it as a finished copy of the stash.
     */
    public function test_a_put_back_over_a_beta_forward_copy_keeps_the_old_version(): void
    {
        mkdir($this->root.'/vendor/acme', 0775, true);
        mkdir($this->root.'/trash', 0775, true);
        $change = new Change(Change::REPLACE, 'acme/p', '1.0.0', '2.0.0');
        $journal = new Journal(EnglishTranslator::make(), $this->root.'/journal.jsonl');
        $journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]);

        $stash = $this->root.'/trash/'.$change->trashName();
        mkdir($stash, 0775, true);
        file_put_contents("$stash/a.php", 'old a.php');
        $live = $this->root.'/vendor/acme/p';
        mkdir($live, 0775, true);
        file_put_contents("$live/a.php", 'new a.php');
        file_put_contents("$live/".Tree::COPIED, '');

        (new Rollback(EnglishTranslator::make(), $this->root.'/vendor', $this->root.'/trash', $journal))->run();

        $this->assertSame('old a.php', @file_get_contents("$live/a.php"), 'the put-back deleted the only old copy and kept the new version');
    }

    /** The same when the new version only adds files, so everything in the stash is in it too: the staged copy still being deleted tells. */
    public function test_a_put_back_over_a_beta_forward_copy_of_an_additive_release_keeps_the_old_version(): void
    {
        $change = new Change(Change::REPLACE, 'acme/p', '1.0.0', '2.0.0');
        $journal = new Journal(EnglishTranslator::make(), $this->root.'/journal.jsonl');
        $journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]);
        $live = $this->root.'/vendor/acme/p';
        $stash = $this->root.'/trash/'.$change->trashName();

        foreach ([$stash.'/a.php', $live.'/a.php', $live.'/added.php', $live.'/'.Tree::COPIED, $this->root.'/work/staging/acme/p/added.php'] as $file) {
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, str_ends_with($file, Tree::COPIED) ? '' : 'the same');
        }

        (new Rollback(EnglishTranslator::make(), $this->root.'/vendor', $this->root.'/trash', $journal, $this->root, $this->root.'/work'))->run();

        $this->assertFileDoesNotExist("$live/added.php", 'the put-back deleted the only old copy and kept the new version');
        $this->assertFileExists("$live/a.php");
    }

    /**
     * The other case a marker naming nothing can mean: a beta put-back copied
     * the stash in across filesystems and was killed deleting it. What is left
     * of the stash matches the live copy, so the live copy is kept.
     */
    public function test_a_put_back_over_a_beta_copy_of_the_stash_keeps_the_whole_copy(): void
    {
        mkdir($this->root.'/vendor/acme', 0775, true);
        mkdir($this->root.'/trash', 0775, true);
        $change = new Change(Change::REPLACE, 'acme/p', '1.0.0', '2.0.0');
        $journal = new Journal(EnglishTranslator::make(), $this->root.'/journal.jsonl');
        $journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]);

        $stash = $this->root.'/trash/'.$change->trashName();
        mkdir($stash, 0775, true);
        file_put_contents("$stash/a.php", 'old a.php');
        mkdir($stash.'.rolledback');
        $live = $this->root.'/vendor/acme/p';
        mkdir($live, 0775, true);
        file_put_contents("$live/a.php", 'old a.php');
        file_put_contents("$live/b.php", 'old b.php');
        file_put_contents("$live/".Tree::COPIED, '');

        (new Rollback(EnglishTranslator::make(), $this->root.'/vendor', $this->root.'/trash', $journal))->run();

        $this->assertSame('old b.php', @file_get_contents("$live/b.php"), 'the half-deleted stash was installed over the whole copy');
        $this->assertDirectoryDoesNotExist($stash);
        $this->assertFileDoesNotExist("$live/".Tree::COPIED);
    }
}
