<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Console;

use Flarum\ExtensionManager\Run\Status;
use Flarum\Console\AbstractCommand;
use Flarum\Foundation\Paths;

/**
 * `php flarum extension-manager:status`: whether an update is running, before anybody
 * touches vendor/. Exit status 0 idle, 1 running, 2 stopped while swapping files.
 *
 * Run\Status reads only files, so on a forum that cannot boot the same answer
 * is in storage/extension-manager/runs/live and swapping.json.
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
            ->setDescription('Say whether an Extension Manager update is running (exit 0 idle, 1 running, 2 stopped while swapping files)');
    }

    protected function fire(): int
    {
        $status = Status::of($this->paths->storage);

        foreach ($status['lines'] as $line) {
            $this->info($line);
        }

        return $status['code'];
    }
}
