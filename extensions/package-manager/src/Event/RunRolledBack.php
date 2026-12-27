<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\ExtensionManager\Run\Run;
use Flarum\User\User;

/** Everything it replaced is back as it was. The actor is who undid it, or who started it when it undid itself. */
class RunRolledBack extends RunEvent
{
    /** @param bool $automatic whether it undid itself, after $run->error */
    public function __construct(
        Run $run,
        string $mode,
        array $packages,
        array $changes,
        ?User $actor,
        bool $fromConsole,
        public readonly bool $automatic,
    ) {
        parent::__construct($run, $mode, $packages, $changes, $actor, $fromConsole);
    }
}
