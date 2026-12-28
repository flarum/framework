<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Event;

use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Run;
use Flarum\User\User;

/**
 * Something happened to a run: an install, an update or a removal.
 *
 * Only RunStarted is dispatched where it happens. A process that ends a run may
 * still have the replaced code loaded, so the other events come from the next web
 * request (or the next start, undo or retry), whoever makes it: use $actor, never
 * the request's. None is dispatched twice; one is missed when that process dies
 * while it does.
 *
 * $run->error and $run->log are for admins: they can quote anything.
 */
abstract class RunEvent
{
    /**
     * @param string $mode 'install', 'update' or 'remove'
     * @param list<string> $packages what was asked for, as vendor/name
     * @param list<Change> $changes what Composer planned, dependencies included; empty when it stopped before that
     * @param User|null $actor who did it; null when that is not known, as from the command line
     * @param bool $fromConsole whether it was asked for on the command line, whatever process carried it out
     */
    public function __construct(
        public readonly Run $run,
        public readonly string $mode,
        public readonly array $packages,
        public readonly array $changes,
        public readonly ?User $actor,
        public readonly bool $fromConsole,
    ) {
    }
}
