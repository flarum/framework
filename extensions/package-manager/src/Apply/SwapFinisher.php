<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Work\Registrar;

/**
 * Takes a site from "swapping" to a state it can boot in: finished, or put back.
 *
 * The swap step uses it, and so does Run\Unfinished at the start of a web
 * request when that step was cut off. Either way the site never stays with
 * vendor/ ahead of its autoloader: the swap is finished and registered, or every
 * swapped package goes back from the trash and the old autoloader is rebuilt.
 * Swapping's marker is removed only once one of those has happened.
 *
 * Needs no Flarum and no database. Nothing has migrated at this point (that is
 * the finalise phase), so putting files back is a complete undo.
 */
class SwapFinisher
{
    public function __construct(
        protected Swapper $swapper,
        protected Registrar $registrar,
        protected Rollback $rollback,
        protected string $storage,
        /**
         * Drops the web server's compiled code, called BEFORE the marker goes.
         * Until then requests wait ("updating"); after it, a PHP-FPM worker that
         * still held the old compiled class map in opcache answered "class not
         * found" for about a second (a shared-hosting test forum, 2026-12-02).
         */
        protected ?\Closure $dropStaleCode = null,
    ) {
    }

    protected function end(): void
    {
        if ($this->dropStaleCode !== null) {
            ($this->dropStaleCode)();
        }

        Swapping::end($this->storage);
    }

    /**
     * @param list<Change> $plan
     * @param bool $register false where Composer would have to run in a process
     *        that loaded code before the swap: the next request registers.
     * @return array{prunedFiles:bool, registered:bool}
     */
    public function finish(array $plan, bool $register): array
    {
        $result = $this->swapper->swapAll($plan);

        if ($register && ! $this->registrar->isRegistered()) {
            $this->registrar->register();
        }

        $registered = $this->registrar->isRegistered();

        if ($registered) {
            $this->end();
        }

        return $result + ['registered' => $registered];
    }

    /**
     * Every swapped package back from the trash, composer.json and composer.lock
     * back from the run's copies, then the autoloader rebuilt for them.
     *
     * @return list<string> what was put back
     */
    public function putBack(): array
    {
        $undone = $this->rollback->run();
        $this->registrar->rebuild();
        $this->end();

        return $undone;
    }
}
