<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Host;

use Flarum\ExtensionManager\Run\NotYet;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\ClientInterface;

/**
 * Gets the web server to run the files a run put in place, rather than its
 * compiled copies of the old ones.
 *
 * One for a whole step: it remembers that the web server didn't answer.
 */
class CompiledCode
{
    /** Seconds. */
    protected const WAIT_CAP = 180;

    protected bool $webDoesNotAnswer = false;

    public function __construct(
        protected TranslatorInterface $translator,
        protected ClientInterface $http,
        protected string $installPath,
        protected string $storagePath,
        protected string $siteUrl,
    ) {
    }

    /**
     * From the command line, asks the web server to reset its compiled code and
     * waits briefly for a request to take it up. True when one did. On the web
     * this process can reset its own, so there is nothing to ask.
     */
    public function resetWeb(): bool
    {
        // Asked again, but not waited for again: the forum is closed, and nothing here changes the answer.
        if ($this->webDoesNotAnswer) {
            Opcache::requestWebReset($this->storagePath);

            return false;
        }

        if (PHP_SAPI !== 'cli' || $this->storagePath === '' || ($health = SiteHealth::at($this->translator, $this->http, $this->siteUrl)) === null) {
            return false;
        }

        Opcache::requestWebReset($this->storagePath);

        // The forum is closed meanwhile, so never for long.
        $until = microtime(true) + 5;

        do {
            $answer = $health->check(1);   // any answer will do; the early bootstrap takes the flag

            if (! Opcache::webResetPending($this->storagePath)) {
                return true;
            }

            // Not reachable from here: the next visitor's request takes it.
            if ($answer['status'] === null) {
                break;
            }

            usleep(500_000);
        } while (microtime(true) < $until);

        $this->webDoesNotAnswer = true;

        return false;
    }

    /**
     * Straight after the files change, as the forum reopens, not at the end of
     * the run: the web server would go on running a package's old compiled
     * extend.php against its new files until it looks at them again.
     *
     * On the web, not at the start of the swap either: a reset cannot complete
     * while this worker still uses the shared cache, and the cache is bypassed
     * until it does.
     */
    public function drop(): void
    {
        if (PHP_SAPI !== 'cli') {
            (new Opcache($this->translator))->clear();
        } elseif (! $this->resetWeb() && $this->storagePath !== '' && ! Opcache::webResetPending($this->storagePath)) {
            Opcache::requestWebReset($this->storagePath);
        }
    }

    /**
     * Keeps the run in progress until the web server runs the new files, where that
     * happens by itself and within WAIT_CAP; otherwise says what is left to do.
     *
     * A run that says "Finished" before then is an update that isn't in effect:
     * an extension enabled in that window is on in the database and unknown to
     * the autoloader, which takes the forum down.
     *
     * @throws NotYet while waiting
     */
    public function waitUntilLive(): string
    {
        if ($this->resetWeb()) {
            return $this->translator->trans('flarum-extension-manager.api.composer.web_cache_cleared');
        }

        $opcache = new Opcache($this->translator);
        $situation = $opcache->situation();
        $result = $opcache->clear();

        // Nothing to wait FOR on a host that never reads files again: they become live when PHP is restarted.
        if ($result['done'] || ! $situation['validates']) {
            return $result['why'];
        }

        $left = $this->liveAt(max(1, (int) $situation['freq'])) - time();

        if ($left > self::WAIT_CAP) {
            return $this->translator->trans('flarum-extension-manager.api.composer.wait_too_long', ['seconds' => $situation['freq']]);
        }

        if ($left > 0) {
            throw new NotYet($this->translator->trans('flarum-extension-manager.api.composer.waiting_reread', ['seconds' => $left]));
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.reread_done');
    }

    /** Whether the web server is still within the time it can take to look at the files again. */
    public function maybeStillOld(): bool
    {
        $situation = (new Opcache($this->translator))->situation();
        $freq = (int) ($situation['freq'] ?? 0);

        return $situation['validates'] && $freq > 0 && $freq <= self::WAIT_CAP && time() < $this->liveAt($freq) + $freq;
    }

    /**
     * When the web server has certainly read the autoloader again: the file whose
     * staleness breaks a site. Counted from its last change, so the steps since
     * then count towards the wait. The margin is because revalidate_freq counts
     * from when a process last looked, not from when the file changed.
     */
    protected function liveAt(int $freq): int
    {
        clearstatcache();

        // And from Composer's install record, written on every run: the autoloader
        // only changes when the set of classes does.
        $changed = max(
            (int) @filemtime($this->installPath.'/vendor/composer/autoload_static.php'),
            (int) @filemtime($this->installPath.'/vendor/composer/installed.json'),
        );

        return ($changed ?: time()) + $freq + 2;
    }
}
