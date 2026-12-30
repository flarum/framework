<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Console\UpdateCommand;
use Flarum\ExtensionManager\Host\Capability;
use Flarum\ExtensionManager\Host\HostCheck;
use Flarum\ExtensionManager\Host\HostCheckResult;
use Flarum\ExtensionManager\Host\HostChecks;
use Flarum\ExtensionManager\Host\PhpBinary;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunAnnouncer;
use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StartLock;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\Steps;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\SavedManifests;
use Flarum\ExtensionManager\Work\UpdateCheck;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Foundation\Paths;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `extension-manager:update` — the admin screen's update, driven from a terminal.
 *
 * Most of what is tested here is what the command REFUSES to do, because
 * every refusal replaces a way of quietly doing nothing:
 *
 *   - a pinned requirement, where Composer answers "nothing to modify" and
 *     exits 0
 *   - a package that is not installed, where `composer update` succeeds and
 *     changes nothing
 *   - a run already in progress, which two drivers would then race
 *
 * Each of those has actually happened. The ones that did it silently are the
 * reason this command exists at all.
 */
final class UpdateCommandTest extends TestCase
{
    private string $dir;

    /** @var array<string,HostCheck> */
    private array $checks = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-update-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/extension-manager', 0775, true);

        // Capability refuses to plan under 160 MB, which a bare CLI can be.
        ini_set('memory_limit', '512M');
    }

    protected function tearDown(): void
    {
        $this->delete($this->dir);
    }

    // ── what it refuses ──────────────────────────────────────────────────────

    /**
     * `composer update` on a package that is not installed does nothing at
     * all and reports success, so a typo would otherwise print a clean run and
     * leave the site exactly as it was.
     */
    public function test_it_refuses_a_package_the_site_does_not_have(): void
    {
        $this->site(require: ['a/thing' => '1.0.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['b/absent']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('b/absent is not installed', $tester->getDisplay());
        $this->assertNull($this->store()->latest(), 'Nothing may be started.');
    }

    public function test_it_refuses_when_another_extensions_check_does(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0'], updates: ['a/thing' => ['from' => '1.0.0', 'to' => '1.1.0']]);
        $this->checks = ['managed' => new class implements HostCheck {
            public function check(): HostCheckResult
            {
                return HostCheckResult::refuse('Managed', 'Acme Hosting updates this forum.');
            }
        }];

        $tester = $this->runCommand(['packages' => ['a/thing']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Acme Hosting updates this forum.', $tester->getDisplay());
        $this->assertNull($this->store()->latest());
    }

    public function test_it_refuses_a_name_that_is_not_a_package(): void
    {
        $this->site(require: [], installed: []);

        $tester = $this->runCommand(['packages' => ['; rm -rf /']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('not a package name', $tester->getDisplay());
    }

    /**
     * And it says how to take it over, because a run left behind by a closed
     * browser tab is exactly the state that used to need someone who knew what
     * a work directory was.
     */
    public function test_it_refuses_when_a_run_is_in_progress_and_says_how_to_drive_it(): void
    {
        $this->site(require: ['a/thing' => '1.0.0'], installed: ['a/thing' => '1.0.0']);
        $this->store()->save(Run::start('r-already-going', time()));

        $tester = $this->runCommand(['packages' => ['a/thing']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('r-already-going', $tester->getDisplay());
        $this->assertStringContainsString('--resume', $tester->getDisplay());
    }

    /**
     * The screen and this command can be pressed at the same moment. The
     * command creates its run under the same start lock, so whichever comes
     * second is refused rather than writing a second run beside the first.
     */
    public function test_it_refuses_while_another_start_holds_the_start_lock(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $other = new StartLock(StorageDir::of($this->dir).'/locks');
        $this->assertTrue($other->acquire());

        try {
            $tester = $this->runCommand(['packages' => ['a/thing']], ['plan' => ['work out the change']]);
        } finally {
            $other->release();
        }

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('An update is already in progress', $tester->getDisplay());
        $this->assertNull($this->store()->latest(), 'Nothing may be started.');
    }

    /** A lock folder that cannot be written is said to be that, not another update. */
    public function test_it_says_when_the_start_lock_cannot_be_made(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root can write anywhere');
        }

        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);
        mkdir($this->dir.'/extension-manager/runs', 0775, true);
        chmod($this->dir.'/extension-manager', 0555);

        try {
            $tester = $this->runCommand(['packages' => ['a/thing']], ['plan' => ['work out the change']]);
        } finally {
            chmod($this->dir.'/extension-manager', 0775);
        }

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Could not create the update lock in '.StorageDir::of($this->dir).'/locks', $tester->getDisplay());
        $this->assertStringNotContainsString('Another update', $tester->getDisplay());
        $this->assertNull($this->store()->latest(), 'Nothing may be started.');
    }

    /**
     * A run that failed before its new lock was meant to stay, without putting
     * the old one back itself (a worker that was killed), hands the next run
     * the old lock to start from, not the new one.
     */
    public function test_a_new_run_starts_from_the_lock_a_failed_run_left_behind_not_its_new_one(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);
        $old = (string) file_get_contents($this->dir.'/composer.lock');

        $failed = (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-failed'))->create();
        file_put_contents($failed->root().'/composer.lock.before', $old);
        file_put_contents($this->dir.'/composer.lock', '{"packages":[{"name":"a/thing","version":"1.1.0"}]}');
        touch($this->dir.'/composer.lock', time() - 60);
        $this->store()->save(Run::start('r-failed', time() - 120)->enteredPhase('apply', time() - 30)->failed('the worker stopped', 'queue worker', time() - 30, 'failed'));

        $tester = $this->runCommand(['packages' => ['a/thing']], ['plan' => ['work out the change']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame($old, file_get_contents($this->dir.'/composer.lock'));
    }

    /** Named alone, core would be refused by Composer: it conflicts with the Tags that stays. */
    #[TestWith([['packages' => ['flarum/core']]])]
    #[TestWith([['--all' => true]])]
    public function test_updating_core_takes_along_what_it_conflicts_with(array $input): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1', 'flarum/flags' => '^2.1']);
        $this->writeCheck($this->newerCore());

        $tester = $this->runCommand($input, ['plan' => ['work out the change']]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Updating flarum/core, flarum/tags', $tester->getDisplay());
        $this->assertSame(['flarum/core', 'flarum/tags'], $this->latestWork()->requested());
    }

    /** What the newer core refuses is only known once the check has been made again. */
    public function test_repin_with_a_check_that_predates_the_newer_core_still_takes_along_what_it_refuses(): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => 'v2.1.1', 'flarum/tags' => '^2.1', 'flarum/flags' => '^2.1']);

        $tester = $this->runCommand(['packages' => ['flarum/core'], '--repin' => true], recheck: fn () => $this->writeCheck($this->newerCore()));

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame(['flarum/core', 'flarum/tags'], $this->latestWork()->requested());
        $this->assertSame(['flarum/core' => 'v2.1.2'], $this->latestWork()->repin());
    }

    /**
     * What the newer core refuses is only known for one the check found, so
     * starting without would move nothing and call everything up to date.
     *
     * @param array<string,mixed>|null $saved the saved check, null for none
     */
    #[TestWith([['updates' => []]])]
    #[TestWith([null])]
    #[TestWith([['checkedAt' => 1700000000, 'updates' => ['flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2', 'conflict' => []]]]])]
    // Saved by a version of the Extension Manager that didn't keep `conflict`.
    #[TestWith([['updates' => ['flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2']]]])]
    public function test_updating_core_checks_again_when_the_saved_check_does_not_know_the_newer_one(?array $saved): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1', 'flarum/flags' => '^2.1']);
        $saved === null ? unlink($this->dir.'/extension-manager/updates.json') : file_put_contents($this->dir.'/extension-manager/updates.json', json_encode($saved + ['checkedAt' => time()]));
        $rechecked = 0;

        $tester = $this->runCommand(['packages' => ['flarum/core']], recheck: function () use (&$rechecked): void {
            $rechecked++;
            $this->writeCheck($this->newerCore());
        });

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('The last check may be out of date, so checking again first.', $this->oneLine($tester));
        $this->assertSame(1, $rechecked);
        $this->assertSame(['flarum/core', 'flarum/tags'], $this->latestWork()->requested());
    }

    public function test_updating_core_goes_on_and_says_so_when_checking_again_gets_no_answer(): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1', 'flarum/flags' => '^2.1']);

        $tester = $this->runCommand(['packages' => ['flarum/core']], recheck: function (): void {
            file_put_contents($this->dir.'/extension-manager/updates.json', json_encode(['checkedAt' => time(), 'updates' => [], 'unreachable' => ['flarum/core', 'flarum/flags']]));
        });

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Could not ask about flarum/core, so going by what was known before.', $this->oneLine($tester));
        $this->assertSame(['flarum/core'], $this->latestWork()->requested());
    }

    /**
     * The newest Flarum isn't the only one: with a range, Composer can find an
     * older one that is still newer than the installed one.
     */
    #[TestWith(['>=2.1.0 <2.1.2', 'v2.1.2', 'which leaves out v2.1.2. That has to be changed by hand.'])]
    #[TestWith(['^2.1', null, 'There is no release of flarum/tags yet that works with the newer Flarum.'])]
    public function test_a_ranged_core_is_started_whatever_keeps_it_from_the_newest_release(string $tags, ?string $along, string $reason): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => '^2.1', 'flarum/tags' => $tags, 'flarum/flags' => '^2.1']);
        $rechecked = 0;
        $check = function () use (&$rechecked, $along): void {
            $rechecked++;
            $this->writeCheck($this->newerCore($along));
        };
        $check();

        $tester = $this->runCommand(['packages' => ['flarum/core']], recheck: $check);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame(2, $rechecked, 'asked again: composer.json or the releases can have changed since');
        $this->assertStringContainsString($reason, $this->oneLine($tester));
        $this->assertSame(['flarum/core', 'flarum/tags'], $this->latestWork()->requested());
        $this->assertSame([], $this->latestWork()->repin());
    }

    /** Raising its pin would only make Composer refuse, and without that it can't move at all. */
    public function test_a_pinned_core_that_cannot_move_is_refused_with_the_reason(): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => 'v2.1.1', 'flarum/tags' => '>=2.1.0 <2.1.2', 'flarum/flags' => '^2.1']);
        $this->writeCheck($this->newerCore());

        $tester = $this->runCommand(['packages' => ['flarum/core'], '--repin' => true], recheck: fn (): null => null);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('composer.json requires flarum/tags at >=2.1.0 <2.1.2, which leaves out v2.1.2.', $this->oneLine($tester));
        $this->assertNull($this->store()->latest(), 'Nothing may be started.');
    }

    /**
     * A nightly --all goes on updating the rest while something keeps Flarum
     * where it is. A pin on a package it was never asked for is one more such thing.
     */
    #[TestWith(['^2.1', 'v2.1.1', [], 'Pass --repin to raise it.'])]
    #[TestWith(['^2.1', '~2.1.0 <2.1.2', [], 'That has to be changed by hand.'])]
    #[TestWith(['v2.1.1', '~2.1.0 <2.1.2', ['--repin' => true], 'That has to be changed by hand.'])]
    public function test_all_leaves_out_flarum_when_it_cannot_move(string $core, string $tags, array $options, string $says): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => $core, 'flarum/tags' => $tags, 'flarum/flags' => '^2.1']);
        $this->writeCheck($this->newerCore() + ['flarum/flags' => ['from' => 'v2.1.1', 'to' => 'v2.1.2']]);

        $tester = $this->runCommand(['--all' => true] + $options, recheck: fn (): null => null);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString($says, $this->oneLine($tester));
        $this->assertSame(['flarum/flags'], $this->latestWork()->requested());
        $this->assertSame([], $this->latestWork()->repin());
    }

    public function test_all_keeps_flarum_when_the_check_knows_an_older_release_it_can_move_to(): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => '^2.1', 'flarum/tags' => 'v2.1.1', 'flarum/flags' => '^2.1']);
        $this->writeCheck(array_replace_recursive($this->newerCore(), ['flarum/core' => ['older' => 'v2.1.1.1']]));

        $tester = $this->runCommand(['--all' => true], recheck: fn (): null => null);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame(['flarum/core', 'flarum/tags'], $this->latestWork()->requested());
    }

    /** A worker killed after Composer wrote the new lock leaves one that says core and Tags have moved. */
    #[TestWith([['packages' => ['flarum/core']]])]
    #[TestWith([['--all' => true]])]
    public function test_what_moves_with_core_is_read_from_the_lock_a_cut_off_run_gets_back(array $input): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => '^2.1', 'flarum/tags' => '^2.1', 'flarum/flags' => '^2.1']);
        $this->writeCheck($this->newerCore());
        $failed = (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-failed'))->create();
        copy($this->dir.'/composer.lock', $failed->root().'/composer.lock.before');
        file_put_contents($this->dir.'/composer.lock', str_replace('v2.1.1', 'v2.1.2', (string) file_get_contents($this->dir.'/composer.lock')));
        touch($this->dir.'/composer.lock', time() - 60);
        $this->store()->save(Run::start('r-failed', time() - 120)->enteredPhase('apply', time() - 30)->failed('the worker stopped', 'queue worker', time() - 30, 'failed'));

        $tester = $this->runCommand($input);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame(['flarum/core', 'flarum/tags'], $this->latestWork()->requested());
    }

    public function test_a_pinned_package_the_newer_core_refuses_is_raised_together_with_it(): void
    {
        $this->siteBeforeANewerCore(['flarum/core' => '^2.1', 'flarum/tags' => 'v2.1.1', 'flarum/flags' => 'v2.1.1']);
        $this->writeCheck($this->newerCore());

        $refused = $this->runCommand(['packages' => ['flarum/core']]);

        $this->assertSame(1, $refused->getStatusCode());
        $this->assertStringContainsString('flarum/tags is pinned at v2.1.1 and would have to be raised to v2.1.2', $this->oneLine($refused));
        $this->assertStringNotContainsString('flarum/flags', $refused->getDisplay());
        $this->assertNull($this->store()->latest(), 'Nothing may be started.');

        $raised = $this->runCommand(['packages' => ['flarum/core'], '--repin' => true]);

        $this->assertSame(0, $raised->getStatusCode(), $raised->getDisplay());
        $this->assertSame(['flarum/core', 'flarum/tags'], $this->latestWork()->requested());
        $this->assertSame(['flarum/tags' => 'v2.1.2'], $this->latestWork()->repin());
    }

    /**
     * A failure the run caught has put the manifests back already. A
     * composer.json edited after that (a repository added, which leaves the
     * lock alone) is not put back over again when this command starts.
     */
    public function test_a_composer_json_edited_after_a_failed_run_keeps_the_edit(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $failed = (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-failed'))->create();
        copy($this->dir.'/composer.json', $failed->root().'/composer.json.before');
        copy($this->dir.'/composer.lock', $failed->root().'/composer.lock.before');
        SavedManifests::restore($failed->root(), $this->dir);

        file_put_contents($this->dir.'/composer.json', json_encode(['require' => ['a/thing' => '^1.0'], 'repositories' => [['type' => 'composer', 'url' => 'https://repo.example.test']]]));
        $edited = (string) file_get_contents($this->dir.'/composer.json');
        $this->store()->save(Run::start('r-failed', time())->enteredPhase('fetch', time())->failed('it stopped', 'fetch', time() + 60, 'failed'));

        $tester = $this->runCommand(['packages' => ['a/thing']], ['plan' => ['work out the change']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame($edited, file_get_contents($this->dir.'/composer.json'));
    }

    /**
     * The failure this command exists to end.
     *
     * Against `"a/thing": "1.0.0"`, `composer update a/thing` answers "Nothing
     * to modify in lock file" and exits 0. Starting a run anyway would go green
     * having moved nothing, which is worse than refusing.
     */
    public function test_a_pinned_package_is_refused_by_name_rather_than_silently_doing_nothing(): void
    {
        $this->site(
            require: ['a/thing' => '1.0.0'],
            installed: ['a/thing' => '1.0.0'],
            updates: ['a/thing' => ['from' => '1.0.0', 'to' => '1.1.0']]
        );

        $tester = $this->runCommand(['packages' => ['a/thing']]);
        $display = $tester->getDisplay();

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('pinned at 1.0.0', $display);
        $this->assertStringContainsString('raised to 1.1.0', $display);
        $this->assertStringContainsString('--repin', $display);
        $this->assertNull($this->store()->latest(), 'Nothing may be started.');
    }

    /**
     * Live box, 2026-10-13: `--repin` straight after v1.21.2 was published.
     * The stored check predated the release, so there was nothing to raise the
     * pin to; the run went through every step, printed "Done." and moved
     * nothing. A pin with no known target is checked again first.
     */
    public function test_repin_with_a_check_that_predates_the_release_checks_again_and_raises_it(): void
    {
        $this->site(require: ['a/thing' => 'v1.0.0'], installed: ['a/thing' => 'v1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing'], '--repin' => true], recheck: function (): void {
            $this->writeCheck(['a/thing' => ['from' => 'v1.0.0', 'to' => 'v1.0.1']]);
        });

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('checking again first', $tester->getDisplay());
        $this->assertStringContainsString('Raising a/thing from v1.0.0 to v1.0.1', $tester->getDisplay());
        $this->assertSame(['a/thing' => 'v1.0.1'], (new WorkDir(EnglishTranslator::make(), $this->dir, $this->store()->latest()?->id ?? ''))->repin());
    }

    /**
     * The check is saved when it runs, and an update does not re-run it, so
     * straight after moving to v1.0.1 it still says "→ v1.0.1". That is not a
     * target: raising v1.0.1 to v1.0.1 moved nothing (live box, 2026-10-13).
     */
    public function test_a_check_that_names_the_version_already_pinned_counts_as_no_target(): void
    {
        $this->site(
            require: ['a/thing' => 'v1.0.1'],
            installed: ['a/thing' => 'v1.0.1'],
            updates: ['a/thing' => ['from' => 'v1.0.0', 'to' => 'v1.0.1']]
        );

        $tester = $this->runCommand(['packages' => ['a/thing'], '--repin' => true], recheck: function (): void {
            $this->writeCheck(['a/thing' => ['from' => 'v1.0.1', 'to' => 'v1.0.2']]);
        });

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('checking again first', $tester->getDisplay());
        $this->assertStringContainsString('Raising a/thing from v1.0.1 to v1.0.2', $tester->getDisplay());
    }

    /** Still nothing newer after asking again: refused, never a green run that moved nothing. */
    public function test_a_pin_with_nothing_newer_even_after_checking_again_is_refused(): void
    {
        $this->site(require: ['a/thing' => '1.0.0'], installed: ['a/thing' => '1.0.0']);
        $rechecked = 0;

        $tester = $this->runCommand(['packages' => ['a/thing'], '--repin' => true], recheck: function () use (&$rechecked): void {
            $rechecked++;
        });

        $this->assertSame(1, $rechecked, 'Asked again exactly once.');
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('pinned at 1.0.0 and no newer version was found', $tester->getDisplay());
        $this->assertNull($this->store()->latest(), 'Nothing may be started.');
    }

    /** Without --repin, the fresh answer still ends in the refusal that names the flag. */
    public function test_a_pin_found_newer_on_checking_again_still_needs_repin(): void
    {
        $this->site(require: ['a/thing' => '1.0.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing']], recheck: function (): void {
            $this->writeCheck(['a/thing' => ['from' => '1.0.0', 'to' => '1.1.0']]);
        });

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('raised to 1.1.0', $tester->getDisplay());
        $this->assertStringContainsString('--repin', $tester->getDisplay());
        $this->assertNull($this->store()->latest());
    }

    /** A range with nothing in the check is Composer's to answer: no extra request. */
    public function test_a_range_is_not_checked_again(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing']], recheck: function (): void {
            $this->fail('A range must not trigger a re-check.');
        });

        $this->assertSame(0, $tester->getStatusCode());
    }

    /**
     * A run whose plan came to nothing finished green and printed "Done.".
     * The exit code is what a script reads, so it must say nothing moved.
     */
    public function test_a_run_that_moved_nothing_exits_non_zero(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing']], ['plan' => ['work out the change'], 'finalise' => ['caches']], planChanges: []);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('nothing moved', $tester->getDisplay());
        $this->assertStringNotContainsString('Done.', $tester->getDisplay());
    }

    // ── what it does ─────────────────────────────────────────────────────────

    /**
     * The permission is written down with the run, not kept in memory: a run
     * outlives the process that started it, and the version raised to must be
     * the one the check found, not whatever a later check says.
     */
    public function test_repin_raises_it_and_records_the_permission_with_the_run(): void
    {
        $this->site(
            require: ['a/thing' => '1.0.0'],
            installed: ['a/thing' => '1.0.0'],
            updates: ['a/thing' => ['from' => '1.0.0', 'to' => '1.1.0']]
        );

        $tester = $this->runCommand(['packages' => ['a/thing'], '--repin' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Raising a/thing from 1.0.0 to 1.1.0', $tester->getDisplay());

        $id = $this->store()->latest()?->id ?? '';
        $this->assertSame(['a/thing' => '1.1.0'], (new WorkDir(EnglishTranslator::make(), $this->dir, $id))->repin());
        $this->assertSame(['a/thing'], (new WorkDir(EnglishTranslator::make(), $this->dir, $id))->requested());
    }

    public function test_it_drives_the_run_to_done_and_prints_what_happened(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing']], [
            'plan' => ['work out the change'],
            'fetch' => ['download a/thing'],
            'apply' => ['move a/thing'],
            'finalise' => ['caches'],
        ]);

        $display = $tester->getDisplay();

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame(Run::DONE, $this->store()->latest()?->state);
        $this->assertStringContainsString('apply move a/thing', $display, 'The log is the point of running it here.');
        $this->assertStringContainsString('Done.', $display);
    }

    /**
     * A line is printed once. A waiting step replaces the last line of the
     * log rather than appending, so anything counting would repeat the tail of
     * the run on every poll.
     */
    public function test_it_prints_each_line_once(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $display = $this->runCommand(['packages' => ['a/thing']], ['apply' => ['one', 'two']])->getDisplay();

        $this->assertSame(1, substr_count($display, 'apply one'));
        $this->assertSame(1, substr_count($display, 'apply two'));
    }

    public function test_resume_takes_over_a_run_it_did_not_start(): void
    {
        $this->site(require: [], installed: []);
        $this->store()->save(Run::start('r-somebody-elses', time()));

        $tester = $this->runCommand(['--resume' => true], ['apply' => ['finish what was started']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Resuming r-somebody-elses', $tester->getDisplay());
        $this->assertSame(Run::DONE, $this->store()->load('r-somebody-elses')?->state);
    }

    /**
     * Once a run swaps this extension's own package, the old code in memory
     * must not carry on: Finishing up goes to a fresh process (1.24.0 to
     * 1.25.0 failed at "register" with "TranslatorInterface, string given").
     */
    #[TestWith([OutputInterface::VERBOSITY_NORMAL])]
    #[TestWith([OutputInterface::VERBOSITY_QUIET])]
    public function test_a_run_that_replaces_the_updater_itself_finishes_in_a_fresh_process(int $verbosity): void
    {
        $this->site(require: ['flarum/extension-manager' => '^1.0'], installed: ['flarum/extension-manager' => '1.0.0']);

        file_put_contents($this->dir.'/flarum', <<<'PHP'
            <?php
            echo implode(' ', array_slice($argv, 1));
            if ((int) getenv('SHELL_VERBOSITY') >= 0) {
                fwrite(STDERR, '<error>resume failed</error>');
            }
            exit(7);
            PHP);

        $env = $_ENV;
        $_ENV['SHELL_VERBOSITY'] = $verbosity === OutputInterface::VERBOSITY_QUIET ? '-1' : '0';

        try {
            $tester = $this->runCommand(['packages' => ['flarum/extension-manager'], '--timeout' => '120'], [
                'apply' => ['flarum/extension-manager'],
                'finalise' => ['register', 'caches'],
            ], options: ['verbosity' => $verbosity, 'capture_stderr_separately' => true]);
        } finally {
            $_ENV = $env;
        }

        $run = $this->store()->latest();
        $this->assertSame(7, $tester->getStatusCode());
        if ($verbosity === OutputInterface::VERBOSITY_NORMAL) {
            $this->assertStringContainsString('extension-manager:update --resume --timeout=120', $tester->getDisplay());
        } else {
            $this->assertSame('', $tester->getDisplay());
        }
        $this->assertSame('<error>resume failed</error>', $tester->getErrorOutput());
        $this->assertSame('finalise', $run?->phase);
        $this->assertStringNotContainsString('finalise register', $tester->getDisplay(), 'Nothing in Finishing up ran with the old code.');
        $this->assertSame(Run::RUNNING, $run?->state);
    }

    public function test_a_run_that_did_not_touch_the_updater_finishes_here(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing']], ['apply' => ['a/thing'], 'finalise' => ['register']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame(Run::DONE, $this->store()->latest()?->state);
    }

    /**
     * How a self-update from a version without the hand-over finishes: the
     * files are in place, so --resume starts Finishing up again with the new code.
     */
    public function test_resume_retries_a_run_that_failed_while_finishing_up(): void
    {
        $this->site(require: [], installed: []);
        $failed = Run::start('r-self-update', time())
            ->enteredPhase('finalise', time())
            ->withItems(['register', 'caches'], time())
            ->failed('TranslatorInterface, string given', 'finalise → register', time(), 'Failed during finalise → register');
        $this->store()->save($failed);

        $tester = $this->runCommand(['--resume' => true], ['finalise' => ['register', 'caches']]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Retrying r-self-update from the start of Finishing up', $tester->getDisplay());
        $this->assertStringContainsString('finalise register', $tester->getDisplay());
        $this->assertSame(Run::DONE, $this->store()->load('r-self-update')?->state);
    }

    public function test_resume_does_not_retry_a_run_that_failed_before_finishing_up(): void
    {
        $this->site(require: [], installed: []);
        $this->store()->save(Run::start('r-early', time())->failed('the disk filled up', 'apply → a/thing', time(), 'Failed'));

        $tester = $this->runCommand(['--resume' => true], ['apply' => ['a/thing']]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertSame(Run::FAILED, $this->store()->load('r-early')?->state);
    }

    public function test_resume_with_nothing_to_resume_says_so(): void
    {
        $this->site(require: [], installed: []);

        $tester = $this->runCommand(['--resume' => true]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('no run to resume', $tester->getDisplay());
    }

    /** A failure is the exit code, not a line somebody has to read. */
    public function test_a_failed_run_exits_non_zero_and_names_the_step(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(
            ['packages' => ['a/thing']],
            ['apply' => ['move a/thing']],
            failOn: 'apply:move a/thing'
        );

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Failed at apply → move a/thing', $tester->getDisplay());
        $this->assertStringContainsString('the disk filled up', $tester->getDisplay());
    }

    /** A failure that moved files can be undone, and the command says where. */
    public function test_a_failed_run_with_something_to_undo_says_to_undo_it(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing']], ['apply' => ['move a/thing']], failOn: 'apply:move a/thing', leave: ['composer.lock.before' => 'OLD-LOCK', 'journal.jsonl' => '']);

        $id = $this->store()->latest()?->id;
        $this->assertStringContainsString("Roll $id back from the Extension Manager screen", $this->oneLine($tester));
    }

    /**
     * One that stopped while planning and put both manifests back has nothing
     * to undo (RunStore::undoable()), so it must not suggest it.
     */
    public function test_a_failed_run_with_nothing_to_undo_says_nothing_was_changed(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);
        $lock = (string) file_get_contents($this->dir.'/composer.lock');
        $json = (string) file_get_contents($this->dir.'/composer.json');

        $tester = $this->runCommand(['packages' => ['a/thing']], ['plan' => ['work out what changes']], failOn: 'plan:work out what changes', leave: [
            'composer.lock.before' => $lock,
            'composer.json.before' => $json,
            SavedManifests::RESTORED => (string) json_encode(['composer.lock' => sha1($lock), 'composer.json' => sha1($json)]),
        ]);

        $display = $this->oneLine($tester);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Nothing was changed, so there is nothing to undo. Fix the cause above, then run this again.', $display);
        $this->assertStringNotContainsString('Roll ', $display);
        $this->assertStringNotContainsString('rolled back', $display);
    }

    private function oneLine(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /**
     * Nothing to do is not a failure. This is the shape somebody puts in a
     * nightly script, and it must not page them for being up to date.
     */
    public function test_all_with_nothing_newer_exits_zero(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['--all' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('already up to date', $tester->getDisplay());
    }

    /**
     * `update --all --repin` must never move a stable forum onto a release
     * candidate, even from a check saved before candidates were filtered out.
     */
    public function test_all_with_repin_never_raises_a_pin_to_a_release_candidate(): void
    {
        $this->site(
            require: ['a/thing' => '1.0.0'],
            installed: ['a/thing' => '1.0.0'],
            updates: ['a/thing' => ['from' => '1.0.0', 'to' => '1.1.0-RC1']]
        );

        $tester = $this->runCommand(['--all' => true, '--repin' => true]);

        $this->assertStringNotContainsString('Raising', $tester->getDisplay());
        $this->assertNull($this->store()->latest(), 'nothing was started');

        // Asking again finds the same candidate, which is still refused.
        $tester = $this->runCommand(['packages' => ['a/thing'], '--repin' => true], recheck: fn (): null => null);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('a/thing is pinned at 1.0.0 and no newer version was found', $tester->getDisplay());
        $this->assertNull($this->store()->latest());
    }

    /**
     * A check saved before a package was removed still named it, and `--all`
     * handed it to the run, which then refused everything because one of the
     * packages was not installed.
     */
    public function test_all_ignores_an_update_for_a_package_no_longer_installed(): void
    {
        $this->site(
            require: ['a/thing' => '^1.0'],
            installed: ['a/thing' => '1.0.0'],
            updates: ['a/thing' => ['from' => '1.0.0', 'to' => '1.1.0'], 'gone/pkg' => ['from' => '1.0.0', 'to' => '2.0.0']]
        );

        $tester = $this->runCommand(['--all' => true]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame(['a/thing'], (new WorkDir(EnglishTranslator::make(), $this->dir, $this->store()->latest()?->id ?? ''))->requested());
    }

    public function test_naming_packages_and_asking_for_all_is_refused(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);

        $tester = $this->runCommand(['packages' => ['a/thing'], '--all' => true]);

        $this->assertSame(1, $tester->getStatusCode());
    }

    /**
     * It drives the run itself and never hands it to a worker.
     *
     * Handing it over would make the exit code a lie: the command would finish
     * successfully while the update it started went on to fail somewhere else,
     * which is precisely what makes this useless in a script.
     */
    public function test_it_never_hands_the_run_to_a_queue_worker(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Console/UpdateCommand.php');

        $this->assertStringNotContainsString('nudge(', $source);
        $this->assertStringNotContainsString('Drivers', $source);
    }

    /** The early bootstrap only guards web requests: the CLI must not start over an unfinished put-back. */
    public function test_it_refuses_while_an_earlier_run_is_still_being_put_back(): void
    {
        $this->site(require: ['a/thing' => '^1.0'], installed: ['a/thing' => '1.0.0']);
        (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-failed'))->create();
        $this->store()->save(Run::start('r-failed', time() - 120)->enteredPhase('apply', time() - 30)->failed('could not move acme/p back', 'apply → swap', time() - 30, 'failed', 'apply', 'swap'));
        \Flarum\ExtensionManager\Apply\Swapping::begin(EnglishTranslator::make(), $this->dir, $this->dir, 'r-failed', \Flarum\ExtensionManager\Apply\Swapping::BACK);

        $tester = $this->runCommand(['packages' => ['a/thing']], ['plan' => ['work out the change']]);

        $this->assertSame('r-failed', $this->store()->latest()?->id, 'a new run was started over the unfinished put-back');
        $this->assertNotSame(0, $tester->getStatusCode());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param array<string,string> $require */
    private function siteBeforeANewerCore(array $require): void
    {
        $this->site($require, ['flarum/core' => 'v2.1.1', 'flarum/tags' => 'v2.1.1', 'flarum/flags' => 'v2.1.1']);
    }

    /** @return array<string,array<string,mixed>> what the check finds once a Flarum that refuses the installed Tags is out */
    private function newerCore(?string $along = 'v2.1.2'): array
    {
        return ['flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2', 'conflict' => ['flarum/tags' => '<2.1.2'], 'along' => ['flarum/tags' => $along]]];
    }

    private function latestWork(): WorkDir
    {
        return new WorkDir(EnglishTranslator::make(), $this->dir, $this->store()->latest()?->id ?? '');
    }

    /**
     * @param array<string,string> $require    what composer.json pins or ranges
     * @param array<string,string> $installed  what composer.lock says is there
     * @param array<string,array{from:string,to:string}> $updates what the check found
     */
    private function site(array $require, array $installed, array $updates = []): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode(['require' => $require]));

        file_put_contents($this->dir.'/composer.lock', json_encode([
            'packages' => array_map(
                fn (string $name, string $version): array => ['name' => $name, 'version' => $version],
                array_keys($installed),
                array_values($installed)
            ),
        ]));

        $this->writeCheck($updates);
    }

    /** @param array<string,array<string,mixed>> $updates */
    private function writeCheck(array $updates): void
    {
        file_put_contents($this->dir.'/extension-manager/updates.json', json_encode([
            'checkedAt' => time(), 'updates' => $updates, 'uncheckable' => [], 'tracking' => [],
        ]));
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,list<string>> $plan what each phase consists of
     * @param (callable():void)|null $recheck stands in for asking Packagist again
     * @param list<array<string,mixed>>|null $planChanges written as the run's plan.json
     * @param array<string,string> $leave files the failing step leaves in the run's work directory
     * @param array<string,mixed> $options
     */
    private function runCommand(array $input, array $plan = [], ?string $failOn = null, ?callable $recheck = null, ?array $planChanges = null, array $leave = [], array $options = []): CommandTester
    {
        $store = $this->store();

        $command = new class(new Paths(['base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir, 'vendor' => $this->dir]), $store, new StepRunner(EnglishTranslator::make(), $store, $this->steps($plan, $failOn, $planChanges, $this->dir, $leave), fn (): int => time()), $recheck ?? fn (): never => throw new \LogicException('No re-check expected.'), $this->hostChecks()) extends UpdateCommand {
            /** @var callable():void */
            private $recheckWith;

            public function __construct(Paths $paths, RunStore $runs, StepRunner $runner, callable $recheck, HostChecks $checks)
            {
                $this->recheckWith = $recheck;
                $starter = new RunStarter(EnglishTranslator::make(), $runs, $runner, $paths, new RunAnnouncer($runs, new Dispatcher(), new NullLogger()), $checks);
                parent::__construct(EnglishTranslator::make(), $paths, $runs, $runner, $starter, $http = new \GuzzleHttp\Client(), new UpdateCheck($paths->storage.'/extension-manager/updates.json', $http), new Capability(EnglishTranslator::make(), $paths->base, new PhpBinary(EnglishTranslator::make())));
            }

            protected function recheck(): void
            {
                ($this->recheckWith)();
            }
        };

        $tester = new CommandTester($command);
        $tester->execute($input, $options);

        return $tester;
    }

    private function hostChecks(): HostChecks
    {
        $container = new Container();

        foreach ($this->checks as $id => $check) {
            $container->instance($id, $check);
        }

        return new HostChecks(EnglishTranslator::make(), $container, array_combine(array_keys($this->checks), array_keys($this->checks)));
    }

    private function store(): RunStore
    {
        return new RunStore(EnglishTranslator::make(), $this->dir.'/extension-manager/runs');
    }

    /**
     * @param array<string,list<string>> $plan
     * @param array<string,string> $leave
     */
    private function steps(array $plan, ?string $failOn, ?array $planChanges, string $dir, array $leave = []): Steps
    {
        return new class($plan, $failOn, $planChanges, $dir, $leave) implements Steps {
            /**
             * @param array<string,list<string>> $plan
             * @param array<string,string> $leave
             */
            public function __construct(private array $plan, private ?string $failOn, private ?array $planChanges, private string $dir, private array $leave)
            {
            }

            public function itemsFor(string $phase, Run $run): array
            {
                return $this->plan[$phase] ?? [];
            }

            public function doItem(string $phase, string $item, Run $run): ?string
            {
                if ($this->failOn === "$phase:$item") {
                    foreach ($this->leave as $file => $content) {
                        file_put_contents((new WorkDir(EnglishTranslator::make(), $this->dir, $run->id))->root().'/'.$file, $content);
                    }

                    throw new \RuntimeException('the disk filled up');
                }

                if ($phase === 'plan' && $this->planChanges !== null) {
                    file_put_contents((new WorkDir(EnglishTranslator::make(), $this->dir, $run->id))->root().'/plan.json', json_encode(['changes' => $this->planChanges]));
                }

                return "$phase $item";
            }
        };
    }

    private function delete(string $path): void
    {
        if (! is_dir($path)) {
            @unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->delete($path.'/'.$entry);
            }
        }

        @rmdir($path);
    }
}
