<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Console;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * For the Extension Manager itself: a queue worker or a terminal that started
 * before an update only knows what the old code registered, so it asks a new
 * process (Work\AfterUpdate).
 */
class AfterUpdateCommand extends AbstractCommand
{
    /** What the list follows, to tell it from anything else that is printed. */
    public const ANSWER = 'after-update: ';

    public function __construct(
        /** @var list<string> */
        protected array $commands,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('extension-manager:after-update')
            ->setDescription('List the commands extensions have run after an update, as JSON')
            ->setHidden();
    }

    protected function fire(): int
    {
        $this->output->writeln(self::ANSWER.json_encode($this->commands, JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

        return 0;
    }
}
