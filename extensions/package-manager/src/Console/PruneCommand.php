<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Console;

use Flarum\Console\AbstractCommand;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Prune\Pruner;
use Flarum\ExtensionManager\Prune\Retention;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * `php flarum extension-manager:prune [--dry-run]` — tidy the rollback copies.
 *
 * Scheduled daily with NO arguments. A scheduled `['--dry-run' => true]`
 * would render as `--dry-run='1'`, which a no-value option refuses — every
 * night, into /dev/null. The flag is for a person at a terminal.
 *
 * What is kept and why is the Pruner's decision, not this command's: the same
 * rule runs at the end of every update and behind the admin screen's button.
 */
class PruneCommand extends AbstractCommand
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('extension-manager:prune')
            ->setDescription('Remove rollback copies and run records that no rollback can use any more.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List what would be removed, and the space it would free, without removing anything.');
    }

    protected function fire(): int
    {
        $dir = StorageDir::of($this->paths->storage);
        $pruner = new Pruner($this->translator, $dir, new Retention($dir));

        try {
            if ($this->input->getOption('dry-run')) {
                return $this->dryRun($pruner);
            }

            $summary = $pruner->prune('console');
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }

        foreach ($summary['names'] as $name) {
            $this->output->writeln('  removed '.$name);
        }

        foreach ($summary['failed'] as $line) {
            $this->error('  could not remove '.$line);
        }

        $this->info(sprintf('Removed %d, freed %s.', $summary['removed'], Pruner::human($summary['freed'])));

        return $summary['failed'] === [] ? 0 : 1;
    }

    protected function dryRun(Pruner $pruner): int
    {
        $plan = $pruner->plan(true);

        $this->output->writeln(sprintf(
            'Days kept: %d. Updates kept: %d. Whichever keeps more applies.',
            $plan['settings']['keepDays'],
            $plan['settings']['keepRuns']
        ));

        foreach ($plan['keep'] as $row) {
            $this->output->writeln(sprintf('  keep    %-5s %s — %s', $row['kind'], $row['name'], $row['why']));
        }

        foreach ($plan['remove'] as $row) {
            $this->output->writeln(sprintf(
                '  remove  %-5s %s (%s) — %s',
                $row['kind'],
                $row['name'],
                Pruner::human((int) $row['bytes']),
                $row['why']
            ));
        }

        $this->info(sprintf(
            'Would remove %d, freeing %s (files and folders: %d). The trash holds %s now (files and folders: %d). Nothing was removed (--dry-run).',
            count($plan['remove']),
            Pruner::human((int) $plan['removeBytes']),
            $plan['removeFiles'],
            Pruner::human((int) $plan['trashBytes']),
            $plan['trashFiles']
        ));

        return 0;
    }
}
