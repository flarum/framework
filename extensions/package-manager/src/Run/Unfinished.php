<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Rollback;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Apply\Swapper;
use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Host\EarlyTranslator;
use Flarum\ExtensionManager\Host\Opcache;
use Flarum\ExtensionManager\Host\PhpOverride;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Host\UpdaterToken;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\InProcess;
use Flarum\ExtensionManager\Work\Registrar;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;
use Throwable;

/**
 * Every web request while Swapping's marker exists, before Flarum boots: booting
 * would load swapped extensions against the old class map.
 *
 * A step holding the run's lock is swapping: answer "being updated". Nothing
 * holding it means the swap was cut off: settle it here, then send the request
 * round again, because this process loaded the autoloader before it was rebuilt.
 *
 * A plan that moves Flarum core is only ever finished forwards once its database
 * bridge has started (old core files must never sit over a migrated database);
 * before that it is put back, since finishing it here would reopen the forum on
 * new core files and an old database.
 */
class Unfinished
{
    public const PASS = 'pass';

    public const UPDATING = 'updating';

    public const STUCK = 'stuck';

    public const AGAIN = 'again';

    public static function honour(string $vendorDir): void
    {
        match (self::respond($vendorDir, $_SERVER)) {
            self::PASS => null,
            self::AGAIN => self::again($_SERVER),
            self::STUCK => self::updating($_SERVER, true),
            default => self::updating($_SERVER),
        };
    }

    /**
     * What this request should do. Settles an abandoned swap as a side effect.
     *
     * @param array<string,mixed> $server
     */
    public static function respond(string $vendorDir, array $server, ?\Closure $make = null): string
    {
        $marker = Swapping::read($vendorDir);

        if ($marker === null) {
            // The bootstrap saw a marker: unreadable, or settled by another request meanwhile
            // (this process loaded the autoloader before that rebuild).
            return Swapping::present($vendorDir) ? self::STUCK : self::AGAIN;
        }

        // Flarum's own updater, called by the step that holds the lock, mid-swap.
        $token = $server[UpdaterToken::SERVER_KEY] ?? null;
        if (($server['REQUEST_METHOD'] ?? '') === 'POST' && is_string($token) && $token !== '' && UpdaterToken::matches($marker['storage'], $token)) {
            return self::PASS;
        }

        if (Swapping::failedRecently($vendorDir, $marker['storage'])) {
            return self::STUCK;
        }

        $lock = self::lock(StorageDir::of($marker['storage']).'/locks/'.$marker['run'].'.lock');

        if (! is_resource($lock)) {
            return $lock;
        }

        try {
            // Another request may have settled it between the read and the lock.
            $current = Swapping::read($vendorDir);

            if ($current === null || $current['run'] !== $marker['run']) {
                return self::AGAIN;
            }

            $self = $make !== null ? $make($current) : new self(EarlyTranslator::make(), $vendorDir, $current['storage'], $current['run']);
            $self->settle($current['direction']);

            return self::AGAIN;
        } catch (Throwable $e) {
            Swapping::failed($vendorDir, $marker['storage']);
            error_log('[extension-manager] an update stopped halfway and could not be finished or undone: '.$e->getMessage());

            return self::STUCK;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The run's lock, or why not: held by a step (updating), or not openable at
     * all, e.g. created by a CLI run and not writable here (stuck, not "wait").
     *
     * @return resource|string
     */
    protected static function lock(string $file)
    {
        if (! is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }

        $handle = @fopen($file, is_file($file) ? 'r' : 'c');

        if ($handle === false) {
            error_log("[extension-manager] cannot open the update lock $file");

            return self::STUCK;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);

            return $wouldBlock ? self::UPDATING : self::STUCK;
        }

        return $handle;
    }

    public function __construct(
        protected TranslatorInterface $translator,
        protected string $vendorDir,
        protected string $storagePath,
        protected string $runId,
    ) {
    }

    /** @return string 'finished' or 'put back'; throws when neither is possible */
    public function settle(string $direction): string
    {
        $work = new WorkDir($this->translator, $this->storagePath, $this->runId);
        $plan = $this->plan($work->root().'/plan.json');

        if ($plan === null) {
            // Without the plan nothing can be proven about the tree: keep the guard up.
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.read_failed', ['path' => $work->root().'/plan.json']));
        }

        ignore_user_abort(true);
        InProcess::raiseLimits();
        SwapFinisher::preload();

        $finisher = $this->finisher($work);
        $movesCore = (bool) array_filter($plan, fn (Change $c) => $c->package === 'flarum/core' && $c->op === Change::REPLACE);

        if ($finisher->putBackDone()) {
            // Put back already, then cut off before the guard came down.
            Swapping::end($this->translator, $this->vendorDir);
            $this->record($this->translator->trans('flarum-extension-manager.api.run.put_back_resumed'), []);

            return 'put back';
        }

        if ($direction === Swapping::BACK || ($movesCore && ! $finisher->bridgeStarted())) {
            $this->record($movesCore && $direction !== Swapping::BACK
                ? $this->translator->trans('flarum-extension-manager.api.run.core_swap_put_back')
                : $this->translator->trans('flarum-extension-manager.api.run.put_back_resumed'), $finisher->putBack());

            return 'put back';
        }

        try {
            // A core whose bridge started is finished forwards (a failure is rethrown, the
            // guard stays up); Flarum's own updater completes its database.
            $finisher->finishOrPutBack($plan);
        } catch (Reverted $e) {
            $this->record($e->getMessage(), $e->undone);

            return 'put back';
        }

        $this->advance();

        return 'finished';
    }

    /**
     * Records the swap item as done, so the run's next driver goes on to
     * Finishing up instead of running the swap again.
     */
    protected function advance(): void
    {
        $store = new RunStore($this->translator, StorageDir::of($this->storagePath).'/runs', $this->vendorDir);
        $run = $store->load($this->runId);

        if ($run !== null && ! $run->isFinished() && $run->phase === 'apply' && $run->current() === ComposerSteps::SWAP) {
            $store->save($run->advanced(time(), $this->translator->trans('flarum-extension-manager.api.run.swap_finished_early')));
        }
    }

    /** @return list<Change>|null */
    protected function plan(string $path): ?array
    {
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        if (! is_array($data) || ! is_array($data['changes'] ?? null)) {
            return null;
        }

        return array_map(fn (array $row) => Change::fromArray($row), array_values($data['changes']));
    }

    protected function finisher(WorkDir $work): SwapFinisher
    {
        $base = dirname($this->vendorDir);
        $journal = new Journal($this->translator, $work->journalPath());

        return new SwapFinisher(
            $this->translator,
            new Swapper($this->translator, new Applier($this->translator, $this->vendorDir, $work->staging(), $work->trash(), $journal), $this->vendorDir),
            new Registrar($this->translator, $base, $work->root(), $this->composer($base)),
            new Rollback($this->translator, $this->vendorDir, $work->trash(), $journal, $base, $work->root()),
            $this->vendorDir,
            $work->root(),
            fn () => (new Opcache($this->translator))->clear(),
        );
    }

    /** The same Composer the run's own steps use (ComposerStepsFactory::composer). */
    protected function composer(string $base): ComposerRunner
    {
        return new ComposerRunner(
            $this->translator,
            $base,
            null,
            $this->storagePath.'/.composer',
            (new PhpOverride($this->translator, $this->storagePath))->get()
        );
    }

    /** @param list<string> $undone */
    protected function record(string $why, array $undone): void
    {
        $store = new RunStore($this->translator, StorageDir::of($this->storagePath).'/runs', $this->vendorDir);
        $run = $store->load($this->runId);

        if ($run === null || $run->isFinished()) {
            return;
        }

        $step = 'apply → '.ComposerSteps::SWAP;
        $store->save($run->revertedAfter($why, $step, [
            $this->translator->trans('flarum-extension-manager.api.run.failed_during', ['step' => $step, 'error' => $why]),
            $this->translator->trans('flarum-extension-manager.api.run.put_back', ['undone' => implode(', ', $undone) ?: $this->translator->trans('flarum-extension-manager.api.run.nothing_to_undo')]),
        ], time()));
    }

    /**
     * The same local page again: only a path on this host, never another origin.
     *
     * @param array<string,mixed> $server
     */
    public static function target(array $server): string
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '/');

        return str_starts_with($uri, '/') && ! str_starts_with($uri, '//') && ! preg_match('/[\\\\\x00-\x1f]/', $uri) ? $uri : '/';
    }

    /**
     * Flarum's API and its admin page: app.request sends no JSON Accept header
     * (core passes its own deserialize), so the path and CSRF header count too.
     *
     * @param array<string,mixed> $server
     */
    public static function wantsJson(array $server): bool
    {
        return str_contains((string) ($server['HTTP_ACCEPT'] ?? ''), 'json')
            || isset($server['HTTP_X_CSRF_TOKEN'])
            || preg_match('#^/(?:[^?]*/)?api(?:/|$|\?)#', (string) ($server['REQUEST_URI'] ?? '')) === 1;
    }

    /** @param array<string,mixed> $server */
    protected static function again(array $server): never
    {
        $method = (string) ($server['REQUEST_METHOD'] ?? 'GET');

        if (($method === 'GET' || $method === 'HEAD') && ! headers_sent()) {
            http_response_code(307);
            header('Location: '.self::target($server));
            header('Cache-Control: no-store');
            exit;
        }

        self::updating($server);
    }

    /**
     * Fixed English: also the answer when building the translator is what failed.
     *
     * @param array<string,mixed> $server
     */
    protected static function updating(array $server, bool $stuck = false): never
    {
        if (! headers_sent()) {
            http_response_code(503);
            header('Retry-After: 5');
            header('Cache-Control: no-store');
            header('X-Extension-Manager: '.($stuck ? 'stuck' : 'updating'));
        }

        $message = $stuck
            ? 'An update stopped halfway and could not be finished or undone automatically. '.Status::PROCEDURE
            : 'This forum is being updated. It will be back in a few seconds.';

        if (self::wantsJson($server)) {
            if (! headers_sent()) {
                header('Content-Type: application/vnd.api+json');
            }
            echo json_encode(['errors' => [['status' => '503', 'code' => $stuck ? 'extension_manager_stuck' : 'extension_manager_updating', 'detail' => $message]]]);
        } else {
            if (! headers_sent()) {
                header('Content-Type: text/html; charset=utf-8');
            }
            echo '<!doctype html><meta charset="utf-8"><title>Updating</title>'
                .($stuck ? '' : '<meta http-equiv="refresh" content="5">')
                .'<p style="font:16px/1.5 system-ui,sans-serif;max-width:32em;margin:15vh auto;padding:0 1em">'
                .htmlspecialchars($message).'</p>';
        }

        exit;
    }
}
