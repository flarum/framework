<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * The scratch space belonging to one run: its plan, its staged downloads, and
 * its journal.
 *
 * Everything a run needs lives together and survives the process. That is
 * what makes a run resumable by a driver that knows nothing except its id — the
 * admin page, a cron tick, or a worker can each pick up a run none of them
 * started, because the whole of it is on disk in one place.
 *
 * Under storage/, which is already writable and already outside the web root.
 */
class WorkDir
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $storagePath,
        protected string $runId,
    ) {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $runId)) {
            throw new RuntimeException("Refusing to build a work directory for run id: $runId");
        }
    }

    public function root(): string
    {
        return StorageDir::of($this->storagePath).'/runs/'.$this->runId;
    }

    public function staging(): string
    {
        return $this->root().'/staging';
    }

    public function journalPath(): string
    {
        return $this->root().'/journal.jsonl';
    }

    /**
     * Whether this run's plan changes a package. The apply phase is one step
     * (see Apply\Swapper), so its items do not name the packages.
     */
    public function plans(string $package): bool
    {
        $plan = json_decode((string) @file_get_contents($this->root().'/plan.json'), true);

        foreach ((array) (is_array($plan) ? ($plan['changes'] ?? []) : []) as $change) {
            if (is_array($change) && ($change['package'] ?? null) === $package) {
                return true;
            }
        }

        return false;
    }

    public function trash(): string
    {
        /*
         * Trash is per-INSTALL, not per-run. A rollback has to be possible
         * long after the run that made it is over and its scratch space is
         * gone — that is the whole difference between "reversible" and
         * "reversible for the next few minutes".
         */
        return StorageDir::of($this->storagePath).'/trash';
    }

    public function create(): self
    {
        foreach ([$this->root(), $this->staging(), $this->trash()] as $dir) {
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.fs.create_failed', ['path' => $dir]), 'file_unwritable', 500);
            }
        }

        return $this;
    }

    /**
     * @param list<string> $packages
     * @param string $mode 'update' for packages already installed, 'install'
     *        for ones being added, 'remove' to take one out. The difference
     *        decides which Composer command the plan phase runs, and it has to
     *        survive the request that chose it.
     */
    /**
     * @param array<string,string> $repin package => the exact version its
     *        requirement should be raised to, for packages the site has pinned
     * @param ?string $core see core()
     */
    public function remember(array $packages, string $mode = 'update', array $repin = [], ?string $core = null): void
    {
        $path = $this->root().'/requested.json';
        $json = (string) json_encode([
            'mode' => in_array($mode, ['install', 'remove'], true) ? $mode : 'update',
            'packages' => array_values($packages),
            /*
             * Written down with everything else, for the same reason the
             * package list is: a run outlives the request that started it. A
             * worker picking this up later must raise the same requirement the
             * admin was shown, not recompute it from a check that may have been
             * refreshed since.
             */
            'repin' => $repin,
            'core' => $core,
        ]);

        if (@file_put_contents($path, $json) !== strlen($json)) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $path]), 'file_unwritable', 500);
        }
    }

    /**
     * What the user actually asked to change.
     *
     * Recorded rather than passed in, because a run outlives the request that
     * started it. A worker picking this up an hour later has only the id, and
     * the difference between "you asked for this" and "this came along with it"
     * has to survive that.
     *
     * @return list<string>
     */
    public function requested(): array
    {
        return array_values((array) ($this->manifest()['packages'] ?? []));
    }

    /**
     * 'install' or 'update'.
     *
     * Read from disk rather than passed along, for the same reason as the
     * package list: a run outlives the request that started it, and a worker
     * picking it up an hour later has only the id. Running `update` on a package
     * that is not installed does nothing at all and reports success, so getting
     * this wrong is silent.
     */
    public function mode(): string
    {
        $mode = (string) ($this->manifest()['mode'] ?? 'update');

        return in_array($mode, ['install', 'remove'], true) ? $mode : 'update';
    }

    /**
     * Which requirements this run was authorised to raise, and to what.
     *
     * @return array<string,string>
     */
    public function repin(): array
    {
        $out = [];

        foreach ((array) ($this->manifest()['repin'] ?? []) as $package => $version) {
            if (is_string($package) && is_string($version) && $version !== '') {
                $out[$package] = $version;
            }
        }

        return $out;
    }

    /** The Flarum version the admin was offered, which the run has to reach or fail; null when it may stop short. */
    public function core(): ?string
    {
        $core = $this->manifest()['core'] ?? null;

        return is_string($core) && $core !== '' ? $core : null;
    }

    /** @return array<string,mixed> */
    protected function manifest(): array
    {
        $path = $this->root().'/requested.json';

        if (! is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }
}
