<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Console;

use Flarum\Console\AbstractCommand;
use Flarum\ExtensionManager\Run\Status;
use Flarum\Foundation\Paths;

/**
 * Needs a forum that boots. Run\Status reads only files, so on one that cannot,
 * the same answer is in vendor/.extension-manager-swapping.json and runs/live.
 */
class StatusCommand extends AbstractCommand
{
    public function __construct(protected Paths $paths)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('extension-manager:status')
            ->setDescription('Say whether an Extension Manager update is running (exit 0 idle, 1 running, 2 stopped while swapping files, 3 stuck)');
    }

    protected function fire(): int
    {
        $status = Status::of($this->paths->storage, $this->paths->vendor);

        foreach ($status['lines'] as $line) {
            $this->info($line);
        }

        return $status['code'];
    }
}
