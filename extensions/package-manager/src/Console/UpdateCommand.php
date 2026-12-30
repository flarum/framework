<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Console;

use Flarum\Console\AbstractCommand;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Host\Capability;
use Flarum\ExtensionManager\Plan\Nightly;
use Flarum\ExtensionManager\Plan\Repin;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Work\Subprocess;
use Flarum\ExtensionManager\Work\UpdateCheck;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\ClientInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;

/**
 * `php flarum extension-manager:update vendor/name` — the update the admin screen
 * does, driven from a terminal.
 *
 * It is the SAME run. Not a second implementation that happens to call
 * Composer: it writes the same work directory, advances the same phases through
 * the same StepRunner, journals the same way and rolls back the same way. A
 * console command that reimplemented any of that would be a second set of bugs
 * and, worse, a second answer to "what actually happened", which is the one
 * thing this extension exists to keep singular.
 *
 * The difference is only who turns the handle. The screen polls `step` because
 * a browser request may be cut off at thirty seconds; here nothing is going to
 * cut us off, so this loops until the run finishes and prints the log as it
 * goes.
 *
 * It deliberately does NOT nudge a queue worker. On a forum with Horizon,
 * handing the run to a worker as well would mean two drivers on one run — the
 * lock in StepRunner makes that safe rather than corrupting, but it also means
 * this process would sit watching someone else work and could not report a
 * failure as its own exit code. Driving it here keeps the exit code truthful,
 * which is the entire reason to want this in a script.
 *
 * Updates only. Installing something new and removing something installed are
 * both available on the Extension Manager screen, and removal in particular has guards
 * — is it a direct requirement, is it still enabled — that belong with the
 * screen that can explain them.
 */
class UpdateCommand extends AbstractCommand
{
    /**
     * Log lines already printed, by index.
     *
     * By index and by value, not by counting. A waiting step REPLACES the
     * last line rather than appending (Run::waiting), so a counter would either
     * miss it or repeat everything after it.
     *
     * @var array<int,string>
     */
    protected array $printed = [];

    /** This extension's own package: once a run swaps it, the old code must stop. */
    protected const SELF = 'flarum/extension-manager';

    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected RunStore $runs,
        protected StepRunner $runner,
        protected RunStarter $starter,
        protected ClientInterface $http,
        protected UpdateCheck $updates,
        protected Capability $capability,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('extension-manager:update')
            ->setDescription('Update installed packages, as one checkpointed run that rolls back if it fails.')
            ->addArgument(
                'packages',
                InputArgument::IS_ARRAY,
                'Packages to update, as vendor/name. Leave empty and pass --all for everything the last check found.'
            )
            ->addOption('all', null, InputOption::VALUE_NONE, 'Update every package the last check found a newer version for.')
            ->addOption(
                'repin',
                null,
                InputOption::VALUE_NONE,
                'Allow raising a requirement this site pins to an exact version. Without it, a pinned package is refused rather than silently skipped.'
            )
            ->addOption('nightly', null, InputOption::VALUE_NONE, 'Move Flarum and its bundled extensions to the nightly build ({major}.x-dev). Undo returns them to the release they were on.')
            ->addOption('resume', null, InputOption::VALUE_NONE, 'Drive the run already in progress instead of starting a new one.')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Stop waiting after this many seconds.', '3600');
    }

    protected function fire(): int
    {
        if ($this->input->getOption('resume')) {
            return $this->resume();
        }

        $named = array_values(array_filter(array_map('strval', (array) $this->input->getArgument('packages'))));
        $all = (bool) $this->input->getOption('all');

        if ($this->input->getOption('nightly')) {
            return $this->nightly();
        }

        if ($all && $named !== []) {
            $this->error('Name the packages, or pass --all. Both together is ambiguous, so nothing was started.');

            return 1;
        }

        $existing = $this->runs->latest();

        if ($existing !== null && ! $existing->isFinished()) {
            $age = time() - $existing->movedAt;

            $this->error("An update is already in progress: {$existing->id}, at {$existing->phase}"
                .($age > 120 ? ', and nothing has moved for '.round($age / 60).' minutes' : '').'.');
            $this->error('Drive it with --resume, or abandon it on the Extension Manager screen. Nothing was started.');

            return 1;
        }

        try {
            $this->starter->settle();
        } catch (RefusedException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $lock = $this->paths->base.'/composer.lock';

        if ($all) {
            $named = array_keys((array) ($this->updates->current($lock)['updates'] ?? []));

            if ($named === []) {
                /*
                 * Exit 0: nothing to do is not a failure, and a script that
                 * runs this nightly should not page anyone over it.
                 */
                $this->info('Everything the last check knows about is already up to date.');

                if ($this->updates->isStale()) {
                    $this->info('That check is no longer fresh, though — run extension-manager:check --force first.');
                }

                return 0;
            }
        }

        if ($named === []) {
            $this->error('Name at least one package as vendor/name, or pass --all.');

            return 1;
        }

        foreach ($named as $package) {
            if (! RunStarter::isPackageName($package)) {
                $this->error("That is not a package name: $package");

                return 1;
            }
        }

        if (($refusal = $this->notInstalled($named)) !== null) {
            /*
             * Refused rather than attempted, because `composer update` on a
             * package that is not installed does nothing at all and reports
             * success. A typo would otherwise print a clean run and leave the
             * site exactly as it was.
             */
            $this->error($refusal);

            return 1;
        }

        if ($this->capability->resolveTier() === Capability::NONE) {
            $this->error('This host does not have enough memory for Composer to work out what an update involves. '
                .'Nothing was started. Ask your host to raise memory_limit to 256 MB and try again.');

            return 1;
        }

        $asked = $named;
        $withFlarum = in_array('flarum/core', $asked, true);
        $repinner = new Repin($this->paths->base.'/composer.json', $this->updates);

        for ($checked = false; ; $checked = true) {
            $named = $this->updates->withRefused($asked, $lock);
            $reasons = $this->whyFlarumStays($repinner, $named);

            // While Flarum stays, a pin is only raised for what was asked for besides it, to what the installed one can run.
            $others = array_values(array_diff($asked, ['flarum/core']));
            $pins = $repinner->pins($reasons === [] ? $named : $others);
            $stuck = array_diff_key($repinner->pinned($reasons === [] ? $named : $others), $pins);
            $newerCore = $repinner->newerCore($asked);

            /*
             * A pin with no newer version in the stored check. Straight
             * after a release the check still predates it, so --repin had
             * nothing to raise to: the run went through every step, said
             * "Done." and moved nothing (live box, 2026-10-13, v1.21.2). Ask
             * again before deciding; refuse if there is still nothing newer.
             *
             * The same for Flarum: what has to move with it, or keeps it back,
             * is only known for a newer one the check found.
             */
            if ($checked || ($stuck === [] && $reasons === [] && (! $withFlarum || ($newerCore !== [] && ! $this->updates->isStale())))) {
                break;
            }

            $this->info('The last check '.($stuck === [] ? 'may be out of date' : 'knows of nothing newer for '.implode(', ', array_keys($stuck))).', so checking again first.');
            $this->recheck();

            if (($silent = array_intersect($named, (array) ($this->updates->cached()['unreachable'] ?? []))) !== []) {
                $this->info('Could not ask about '.implode(', ', $silent).', so going by what was known before.');
            }
        }

        if (($along = array_diff($named, $asked)) !== []) {
            $this->info('The newer Flarum does not work with the installed version of '.implode(', ', $along).', so that has to move with it.');
        }

        if ($reasons !== []) {
            // Unless composer.json pins it, Composer can find an older Flarum that is still newer than the installed one.
            // With --all only when the check knows one: without, Composer can refuse the whole run.
            $stays = $all ? ! isset($newerCore['older']) : $repinner->pinned(['flarum/core']) !== [];
            $refuse = $stays && (! $all || $others === []);

            foreach ($reasons as $reason) {
                $refuse ? $this->error($reason) : $this->info($reason);
            }

            if ($refuse) {
                $this->error('Nothing was started.');

                return 1;
            }

            if ($stays) {
                $this->info('Flarum stays as it is. Updating the others.');
                $named = $others;
            }
        }

        if ($stuck !== []) {
            foreach ($stuck as $package => $constraint) {
                $this->error("$package is pinned at $constraint and no newer version was found that works here, so an update cannot move it.");
            }

            $this->error('Nothing was started.');

            return 1;
        }

        $repin = [];

        if ($pins !== []) {
            if (! $this->input->getOption('repin')) {
                /*
                 * The failure this command exists to end. Without the flag
                 * we could still start a run, and Composer would answer
                 * "Nothing to modify in lock file", exit 0, and the run would
                 * go green having moved nothing. Refusing, by name, with the
                 * flag that fixes it, is the only honest answer.
                 */
                $this->error(count($pins).' package(s) are pinned to an exact version, so an update cannot move them:');

                foreach ($pins as $package => $pin) {
                    $this->error("  $package is pinned at {$pin['from']} and would have to be raised to {$pin['to']}");
                }

                $this->error('Nothing was started. Pass --repin to raise those requirements to the version the check found.');

                return 1;
            }

            foreach ($pins as $package => $pin) {
                $repin[$package] = $pin['to'];
                $this->info("Raising $package from {$pin['from']} to {$pin['to']}.");
            }
        }

        $run = $this->start($named, $repin);

        if ($run === null) {
            return 1;
        }

        $this->info('Updating '.implode(', ', $named));

        return $this->pump($run);
    }

    /**
     * What keeps Flarum from the newest release: a package that one refuses
     * has no release for it, or composer.json leaves that out.
     *
     * A pin that --repin raises is refused with that flag's name when Flarum
     * was asked for by name. With --all it must not stop the others.
     *
     * @param list<string> $named
     * @return list<string>
     */
    protected function whyFlarumStays(Repin $repinner, array $named): array
    {
        $along = $repinner->newerCore($named)['along'] ?? [];
        $pins = $repinner->pins($named);
        $reasons = [];

        foreach (array_keys($along, null, true) as $package) {
            $reasons[] = "There is no release of $package yet that works with the newer Flarum.";
        }

        foreach ($repinner->held($named) as $package => $constraint) {
            if (! isset($pins[$package]) || ($this->input->getOption('all') && ! $this->input->getOption('repin'))) {
                $reasons[] = "composer.json requires $package at $constraint, which leaves out ".($along[$package] ?? 'what works with the newer Flarum')
                    .(isset($pins[$package]) ? '. Pass --repin to raise it.' : '. That has to be changed by hand.');
            }
        }

        return $reasons;
    }

    /**
     * @param list<string> $packages
     * @param array<string,string> $repin
     */
    protected function start(array $packages, array $repin): ?Run
    {
        try {
            return $this->starter->start($packages, 'update', $repin);
        } catch (RefusedException $e) {
            $this->error($e->getMessage());

            return null;
        }
    }

    /**
     * Finish a run in a fresh process, after this one replaced its own code.
     */
    protected function handOver(Run $run): int
    {
        if ($this->capability->inProcess()) {
            return $this->resumeManually($run);
        }

        try {
            $process = new Subprocess(
                [PHP_BINARY, $this->paths->base.'/flarum', 'extension-manager:update', '--resume', '--timeout='.(int) $this->input->getOption('timeout')],
                $this->paths->base,
                // Let the parent filter quiet output so the child still emits its errors.
                $this->output->isQuiet() ? ['SHELL_VERBOSITY' => '0'] : [],
                timeout: null
            );
            $process->disableOutput();

            $this->info('This update replaced the updater itself, so a fresh process finishes it with the new code.');

            return $process->run(function (string $type, string $chunk): void {
                $output = $type === Subprocess::ERR && $this->output instanceof ConsoleOutputInterface
                    ? $this->output->getErrorOutput()
                    : $this->output;

                $verbosity = $type === Subprocess::ERR ? OutputInterface::VERBOSITY_QUIET : OutputInterface::VERBOSITY_NORMAL;
                $output->write($chunk, false, OutputInterface::OUTPUT_RAW | $verbosity);
            });
        } catch (ExceptionInterface) {
            return $this->resumeManually($run);
        }
    }

    protected function resumeManually(Run $run): int
    {
        $this->error("This update replaced the updater itself, so {$run->id} has to finish with the new code. "
            .'Run `php flarum extension-manager:update --resume`, or open the Extension Manager in the admin panel.');

        return 1;
    }

    protected function resume(): int
    {
        $run = $this->runs->latest();

        if ($run === null) {
            $this->error('There is no run to resume.');

            return 1;
        }

        /*
         * A run that failed while Finishing up is retried from that phase's
         * first step: the files are already in place and every step there can
         * be repeated. This is how a self-update from a version without the
         * hand-over below finishes: run --resume, and the new code completes it.
         */
        if ($run->state === Run::FAILED && $run->phase === 'finalise') {
            try {
                $retried = $this->starter->retryFinishing($run, "Retrying Finishing up from its first step, after: {$run->error}");
            } catch (RefusedException $e) {
                $this->error($e->getMessage());

                return 1;
            }

            if ($retried !== null) {
                $this->info("Retrying {$run->id} from the start of Finishing up.");

                return $this->pump($retried);
            }

            // Undone or retried by somebody else since it was read, or a newer run has started: that one is not ours.
            $run = $this->runs->load($run->id) ?? $run;
        }

        if ($run->isFinished()) {
            $this->info("The last run ({$run->id}) already finished: {$run->state}.");

            return $run->state === Run::DONE ? 0 : 1;
        }

        $this->info("Resuming {$run->id}, at {$run->phase}.");

        return $this->pump($run);
    }

    /**
     * Turn the handle until the run stops, printing what it says as it says it.
     */
    protected function pump(Run $run): int
    {
        // Continuation leaves a run alone while the command line drives it (or stopped it on purpose).
        @touch((new WorkDir($this->translator, $this->paths->storage, $run->id))->root().'/'.\Flarum\ExtensionManager\Run\Continuation::CLI_DRIVEN);

        $deadline = time() + max(60, (int) $this->input->getOption('timeout'));
        $replacedItself = false;

        while (true) {
            $this->emit($run->log);

            if ($run->isFinished()) {
                break;
            }

            /*
             * This process has the old version of this extension loaded. Once
             * its own package has been swapped, the rest must run in a fresh
             * process: the old classes in memory meeting new files on disk
             * fail as soon as a constructor has changed (1.24.0 to 1.25.0,
             * "TranslatorInterface, string given" at Finishing up).
             */
            if ($run->phase === 'apply' && (in_array(static::SELF, $run->items, true) || (new WorkDir($this->translator, $this->paths->storage, $run->id))->plans(static::SELF))) {
                $replacedItself = true;
            }

            if ($replacedItself && $run->phase === 'finalise') {
                return $this->handOver($run);
            }

            if (time() > $deadline) {
                /*
                 * The run is NOT abandoned or rolled back here. It is on
                 * disk, mid-phase, and resumable — deciding to undo somebody's
                 * half-finished update because a timeout elapsed is not this
                 * command's call to make.
                 */
                $this->error("Gave up waiting after {$this->input->getOption('timeout')}s. "
                    ."The run is not lost: {$run->id} is at {$run->phase} and `extension-manager:update --resume` will carry on.");

                return 1;
            }

            $run = $this->runner->step($run->id);

            if ($this->runner->needsWebRequest()) {
                $this->emit($run->log);
                $this->error("This host cannot start separate processes, so the rest of {$run->id} has to run from "
                    .'the web: open the Extension Manager in the admin panel and it will carry on from here.');

                return 1;
            }

            if ($this->runner->wasBusy() || $this->runner->wasWaiting()) {
                // Another driver has it, or the work is done but not live yet.
                $this->pause();
            }
        }

        if ($run->state === Run::DONE && $this->movedNothing($run)) {
            /*
             * Green, and nothing changed. Whatever the reason — a dependency
             * holding it back, a constraint — the exit code must not say this
             * update happened. The plan's own sentence is in the log above.
             */
            $this->error("Finished, but nothing moved: {$run->id} changed no package. See the log above for why.");

            return 1;
        }

        if ($run->state === Run::DONE) {
            $this->info('Done.');

            return 0;
        }

        if ($run->state === Run::ROLLBACK) {
            $this->error("Rolled back at {$run->errorStep}: {$run->error}");
            $this->error('The site is as it was before this started.');

            return 1;
        }

        $this->error("Failed at {$run->errorStep}: {$run->error}");

        // The same answer the screen and the rollback request go by.
        $refusal = $this->runs->whyNotUndoable($run);

        if ($this->runs->undoable($run)) {
            $this->error("Nothing was rolled back automatically. Roll {$run->id} back from the Extension Manager screen, "
                .'or fix the cause and run this again.');
        } elseif ($refusal === null || $refusal->getType() === 'nothing_to_roll_back') {
            $this->error('Nothing was changed, so there is nothing to undo. Fix the cause above, then run this again.');
        } else {
            $this->error($refusal->getMessage());
        }

        return 1;
    }

    /**
     * Print log lines that are new, or that have changed in place.
     *
     * @param list<string> $log
     */
    protected function emit(array $log): void
    {
        foreach ($log as $i => $line) {
            if (($this->printed[$i] ?? null) === $line) {
                continue;
            }

            $this->printed[$i] = $line;
            $this->info('  '.$line);
        }
    }

    /** Which of these the site does not actually have, if any. */
    protected function notInstalled(array $packages): ?string
    {
        $lock = @file_get_contents($this->paths->base.'/composer.lock');

        if ($lock === false) {
            // Nothing to check against; the plan phase will say so properly.
            return null;
        }

        $data = (array) json_decode($lock, true);
        $have = [];

        foreach (array_merge((array) ($data['packages'] ?? []), (array) ($data['packages-dev'] ?? [])) as $package) {
            if (isset($package['name'])) {
                $have[(string) $package['name']] = true;
            }
        }

        $missing = array_values(array_filter($packages, fn (string $p): bool => ! isset($have[$p])));

        if ($missing === []) {
            return null;
        }

        return implode(', ', $missing).' is not installed, so there is nothing to update. '
            .'Install it from the Extension Manager screen first. Nothing was started.';
    }

    /** See Plan\Nightly: the server works out what moves, and to which branch. */
    protected function nightly(): int
    {
        $existing = $this->runs->latest();

        if ($existing !== null && ! $existing->isFinished()) {
            $this->error('An update is already in progress. Drive it with --resume, or abandon it on the Extension Manager screen. Nothing was started.');

            return 1;
        }

        $targets = (new Nightly($this->paths->base.'/composer.json', $this->paths->base.'/composer.lock', $this->http))->targets();

        if ($targets === []) {
            $this->error('There is no nightly build to move to: Packagist has no development branch for this Flarum, or could not be reached. Nothing was started.');

            return 1;
        }

        $run = $this->start(array_keys($targets), $targets);

        if ($run === null) {
            return 1;
        }

        $this->info('Moving '.count($targets).' Flarum package(s) to '.reset($targets).': '.implode(', ', array_keys($targets)));

        return $this->pump($run);
    }

    /** An update whose plan was worked out and came to nothing. */
    protected function movedNothing(Run $run): bool
    {
        $plan = (new WorkDir($this->translator, $this->paths->storage, $run->id))->root().'/plan.json';

        return is_file($plan) && (((array) json_decode((string) file_get_contents($plan), true))['changes'] ?? null) === [];
    }

    /**
     * Ask Packagist and the site's protected repositories again, as
     * extension-manager:check --force does. Overridable so the tests need no network.
     */
    protected function recheck(): void
    {
        $this->updates->refreshSite($this->translator, $this->paths->base);
    }

    /**
     * Overridable so the tests can drive a run without waiting on a clock.
     */
    protected function pause(): void
    {
        usleep(500_000);
    }
}
