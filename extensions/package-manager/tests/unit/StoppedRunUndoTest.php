<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Api\Controller\RollbackController;
use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Rollback;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Host\HostChecks;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunAnnouncer;
use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\Steps;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Tests\Unreached;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Fetcher;
use Flarum\ExtensionManager\Work\SavedManifests;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use GuzzleHttp\Client;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A run that stopped before anything in vendor/ moved, and put both manifests
 * back, has nothing left to undo. Offering Undo anyway put the old lock back
 * over the one an admin had since made by hand, with the new files still in
 * place (flarum/framework#5997).
 */
class StoppedRunUndoTest extends TestCase
{
    private string $dir;
    private string $work;
    private string $json;
    private string $lock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/em-stopped-undo-'.bin2hex(random_bytes(6));
        $this->work = $this->dir.'/storage/extension-manager/runs/r1';
        mkdir($this->work.'/staging', 0775, true);
        mkdir($this->dir.'/vendor', 0775, true);

        $this->json = (string) json_encode(['require' => ['acme/widget' => '^1.0']]);
        $this->lock = (string) json_encode(['packages' => [['name' => 'acme/widget', 'version' => '1.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.test/widget-1.zip']]]]);
        file_put_contents($this->dir.'/composer.json', $this->json);
        file_put_contents($this->dir.'/composer.lock', $this->lock);
    }

    protected function tearDown(): void
    {
        @chmod($this->dir, 0775);
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_an_update_refused_while_planning_offers_no_undo(): void
    {
        // Composer resolves to a version with no download: the plan refuses it.
        $run = $this->plan(json_encode(['packages' => [['name' => 'acme/widget', 'version' => '2.0.0', 'source' => ['type' => 'git', 'url' => 'https://git.example.test/widget.git', 'reference' => 'abc']]]]), 'publishes no download');

        $this->assertSame($this->lock, file_get_contents($this->dir.'/composer.lock'));
        $this->assertNotUndoable($run);
    }

    /** The same for any other failure while planning: here Composer itself refuses. */
    public function test_any_run_that_stops_while_planning_with_both_manifests_put_back_offers_no_undo(): void
    {
        $run = $this->plan(null, 'could not be resolved');

        $this->assertNotUndoable($run);
    }

    /** And while downloading: nothing in vendor/ has moved yet either. */
    public function test_a_run_that_stops_while_downloading_offers_no_undo(): void
    {
        $this->savedAndNew();
        file_put_contents($this->work.'/plan.json', json_encode(['changes' => [['op' => 'replace', 'package' => 'acme/widget', 'from' => '1.0.0', 'to' => '2.0.0']], 'sources' => []]));

        $this->fail_($this->steps(null), 'fetch', 'acme/widget');

        $this->assertNotUndoable($this->failedIn('fetch'));
    }

    /** Ian's run: the printed commands, then Undo. The lock they wrote is not touched. */
    public function test_the_undo_request_refuses_it_too_and_leaves_what_was_run_by_hand(): void
    {
        $run = $this->plan(null, 'could not be resolved');
        file_put_contents($this->dir.'/composer.lock', 'BY-HAND');
        file_put_contents($this->dir.'/composer.json', 'BY-HAND-JSON');

        try {
            $this->undo($run);

            throw new Unreached('the undo request ran for a run with nothing to undo');
        } catch (RefusedException $e) {
            $this->assertSame('nothing_to_roll_back', $e->getType());
            $this->assertStringContainsString('put back', $e->getMessage());
        }

        $this->assertSame('BY-HAND', file_get_contents($this->dir.'/composer.lock'));
        $this->assertSame('BY-HAND-JSON', file_get_contents($this->dir.'/composer.json'));
    }

    /** A restore that could not write leaves the new manifests in place: Undo stays, and puts them back. */
    public function test_a_run_whose_manifests_could_not_be_put_back_stays_undoable(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root can write anywhere');
        }

        $this->savedAndNew();
        chmod($this->dir, 0555);

        try {
            SavedManifests::restore($this->work, $this->dir);
        } finally {
            chmod($this->dir, 0775);
        }

        $this->assertSame('NEW-LOCK', file_get_contents($this->dir.'/composer.lock'));
        $this->assertUndoable($this->failedIn('plan'));
    }

    /** One of the two put back is not both: the other still describes the new site. */
    public function test_a_run_with_only_one_manifest_put_back_stays_undoable(): void
    {
        $this->savedAndNew();
        SavedManifests::putBack($this->work, $this->dir, ['composer.lock']);
        // As restore() records it when composer.json could not be written.
        file_put_contents($this->work.'/'.SavedManifests::RESTORED, json_encode(['composer.lock' => sha1_file($this->dir.'/composer.lock'), 'composer.json' => sha1('NEW-JSON')]));

        $this->assertUndoable($this->failedIn('plan'));
    }

    /** Once files have moved there is something to undo, whatever happened to the manifests. */
    public function test_a_run_that_moved_files_stays_undoable(): void
    {
        $this->savedAndNew();
        SavedManifests::restore($this->work, $this->dir);
        file_put_contents($this->work.'/journal.jsonl', '');

        $this->assertUndoable($this->failedIn('apply'));
    }

    /**
     * Killed while planning, before it could put anything back: Undo is how
     * the manifests go back until the next start does it. After that start,
     * nothing is left.
     */
    public function test_a_run_killed_while_planning_is_undoable_until_the_next_start_puts_it_back(): void
    {
        $this->savedAndNew();
        $run = $this->failedIn('plan', time() + 60);

        $this->assertUndoable($run);

        $this->assertSame(['composer.lock', 'composer.json'], SavedManifests::afterFailedRun($run, $this->work, $this->dir));
        $this->assertNotUndoable($run);
    }

    /**
     * Stored before this change: the record of the restore is the one the run
     * has always written, so a refused run already on disk offers no Undo either.
     */
    public function test_a_refused_run_stored_before_this_change_offers_no_undo(): void
    {
        $this->savedAndNew();
        file_put_contents($this->dir.'/composer.lock', 'OLD-LOCK');
        file_put_contents($this->dir.'/composer.json', 'OLD-JSON');
        file_put_contents($this->work.'/'.SavedManifests::RESTORED, json_encode(['composer.lock' => sha1('OLD-LOCK'), 'composer.json' => sha1('OLD-JSON')]));
        // Then the admin ran Composer by hand.
        file_put_contents($this->dir.'/composer.lock', 'BY-HAND');

        $this->assertNotUndoable($this->failedIn('plan'));
    }

    // ── a restore record from an earlier attempt ─────────────────────────────

    /**
     * Ian's sequence: an attempt is refused and puts the manifests back, but
     * the request dies before the run is saved as failed. The retry resolves
     * and writes new manifests, and is killed too. The first attempt's record
     * must not hide Undo while the new manifests are live.
     */
    public function test_a_retry_killed_after_writing_new_manifests_keeps_undo_and_undo_puts_the_old_ones_back(): void
    {
        $this->refusedThenKilledRetry();
        $run = $this->failedIn('plan', time() + 60);

        $this->assertUndoable($run);

        $journal = new Journal(EnglishTranslator::make(), $this->work.'/journal.jsonl');
        (new Rollback(EnglishTranslator::make(), $this->dir.'/vendor', $this->dir.'/storage/extension-manager/trash', $journal, $this->dir, $this->work))->run();

        $this->assertSame($this->lock, file_get_contents($this->dir.'/composer.lock'));
        $this->assertSame($this->json, file_get_contents($this->dir.'/composer.json'));
    }

    /** The same run left alone: the next start puts the old manifests back, and then nothing is left to undo. */
    public function test_a_retry_killed_after_writing_new_manifests_is_put_back_by_the_next_start(): void
    {
        $this->refusedThenKilledRetry();
        $run = $this->failedIn('plan', time() + 60);

        $this->assertSame(['composer.lock', 'composer.json'], SavedManifests::afterFailedRun($run, $this->work, $this->dir));
        $this->assertSame($this->lock, file_get_contents($this->dir.'/composer.lock'));
        $this->assertSame($this->json, file_get_contents($this->dir.'/composer.json'));
        $this->assertNotUndoable($run);
    }

    /** A record that cannot be removed stops the attempt before Composer runs, rather than outliving it. */
    public function test_a_restore_record_that_cannot_be_removed_stops_the_attempt_before_composer(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root can write anywhere');
        }

        $this->plan(null, 'could not be resolved');
        chmod($this->work, 0555);

        try {
            $message = $this->fail_($this->steps(json_encode(['packages' => []])), 'plan', 'work out what changes');
        } finally {
            chmod($this->work, 0775);
        }

        $this->assertStringContainsString('Could not remove', $message);
        $this->assertSame($this->lock, file_get_contents($this->dir.'/composer.lock'), 'Composer must not have run');
        $this->assertNotUndoable($this->failedIn('plan'));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** Refused and put back, not saved as failed; then a retry that wrote new manifests and never came back. */
    private function refusedThenKilledRetry(): void
    {
        $this->plan(json_encode(['packages' => [['name' => 'acme/widget', 'version' => '2.0.0', 'source' => ['type' => 'git', 'url' => 'https://git.example.test/widget.git', 'reference' => 'abc']]]]), 'publishes no download');
        $this->assertFileExists($this->work.'/'.SavedManifests::RESTORED);

        // The retry, past doItem's catch, as a kill leaves it: Composer has written, nothing puts it back.
        $retry = $this->steps(json_encode(['packages' => [['name' => 'acme/widget', 'version' => '2.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.test/widget-2.zip']]]]));
        (new \ReflectionMethod($retry, 'item'))->invoke($retry, 'plan', 'work out what changes', Run::start('r1', time()));
        file_put_contents($this->dir.'/composer.json', (string) json_encode(['require' => ['acme/widget' => '^2.0']]));

        $this->assertNotSame($this->lock, file_get_contents($this->dir.'/composer.lock'));
    }

    private function assertNotUndoable(Run $run): void
    {
        $store = $this->store();
        $store->save($run);

        $this->assertFalse($store->undoable($run));
        $this->assertFalse($store->present($run)['undoable']);
    }

    private function assertUndoable(Run $run): void
    {
        $store = $this->store();
        $store->save($run);

        $this->assertTrue($store->undoable($run));
        $this->assertTrue($store->present($run)['undoable']);
    }

    /** The saved copies are the old manifests, the live files the new ones a plan wrote. */
    private function savedAndNew(): void
    {
        file_put_contents($this->work.'/composer.json.before', 'OLD-JSON');
        file_put_contents($this->work.'/composer.lock.before', 'OLD-LOCK');
        file_put_contents($this->dir.'/composer.json', 'NEW-JSON');
        file_put_contents($this->dir.'/composer.lock', 'NEW-LOCK');
    }

    /** Plan with Composer writing $resolves as the new lock (null: Composer fails), and expect it to stop. */
    private function plan(?string $resolves, string $why): Run
    {
        $this->assertStringContainsString($why, $this->fail_($this->steps($resolves), 'plan', 'work out what changes'));

        return $this->failedIn('plan');
    }

    private function fail_(ComposerSteps $steps, string $phase, string $item): string
    {
        try {
            $steps->doItem($phase, $item, Run::start('r1', time()));
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        throw new Unreached('the step should have failed');
    }

    private function failedIn(string $phase, ?int $at = null): Run
    {
        $at ??= time();

        return Run::start('r1', $at - 60)->enteredPhase($phase, $at - 30)->failed('it stopped', $phase, $at, 'failed');
    }

    private function store(): RunStore
    {
        return new RunStore(EnglishTranslator::make(), $this->dir.'/storage/extension-manager/runs');
    }

    private function undo(Run $run): void
    {
        $translator = EnglishTranslator::make();
        $store = $this->store();
        $store->save($run);
        $paths = new Paths(['base' => $this->dir, 'public' => $this->dir.'/public', 'storage' => $this->dir.'/storage', 'vendor' => $this->dir.'/vendor']);
        $runner = new StepRunner($translator, $store, $this->createStub(Steps::class), fn (): int => time());
        $starter = new RunStarter($translator, $store, $runner, $paths, new RunAnnouncer($store, new Dispatcher(), new NullLogger()), new HostChecks($translator, new Container(), []));

        (new RollbackController($translator, $store, $paths, $starter))->handle(
            RequestUtil::withActor((new ServerRequest())->withParsedBody(['run' => $run->id]), $this->createStub(User::class))
        );
    }

    private function steps(?string $resolves): ComposerSteps
    {
        $translator = EnglishTranslator::make();
        $journal = new Journal($translator, $this->work.'/journal.jsonl');

        // Never reaches Composer: writes $resolves as the new lock, or fails.
        $composer = new class($translator, $this->dir, $resolves) extends ComposerRunner {
            public function __construct(TranslatorInterface $translator, string $installPath, private ?string $resolves)
            {
                parent::__construct($translator, $installPath);
            }

            public function canSpawn(): bool
            {
                return true;
            }

            public function inProcess(): bool
            {
                return false;
            }

            public function run(array $args, int $timeout = 600): array
            {
                if ($this->resolves === null) {
                    return ['code' => 1, 'output' => 'Your requirements could not be resolved.'];
                }

                file_put_contents($this->installPath.'/composer.lock', $this->resolves);

                return ['code' => 0, 'output' => ''];
            }
        };

        return new ComposerSteps(
            $translator,
            $this->dir,
            $this->work,
            $composer,
            new Fetcher($translator, new Client(), $this->work.'/staging'),
            new Applier($translator, $this->dir.'/vendor', $this->work.'/staging', $this->dir.'/storage/extension-manager/trash', $journal),
            $journal,
            new Client(),
            ['acme/widget'],
            'update',
        );
    }
}
