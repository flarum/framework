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
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\InProcess;
use Flarum\ExtensionManager\Work\Registrar;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Locale\TranslatorInterface;
use Throwable;

/**
 * The start of every web request while an update's files are being swapped.
 *
 * Runs from bootstrap/web-reset.php, before Flarum boots any extension. While
 * Swapping's marker exists, booting would load swapped extensions against the
 * old class map, so the request does one of two things instead:
 *
 *  - a step is holding the run's lock and doing the swap: answer 503 "being
 *    updated, back in a moment" (seconds: the swap is one step);
 *  - nothing holds it, so whatever was swapping stopped (a host that cut the
 *    request, a browser that left, a worker that died): finish the swap and
 *    register it here, or put every swapped package back when that fails, and
 *    then let this request boot normally.
 *
 * So a site is never left on a white page by an update that stopped halfway, and
 * no admin page has to be open for it to recover: the next request, from
 * anybody, does it. Registering here is safe where it was not in the step that
 * swapped: nothing in this process loaded code before the swap.
 */
class Unfinished
{
    public static function honour(string $vendorDir, string $storagePath): void
    {
        $id = Swapping::runId($storagePath);

        if ($id === null) {
            return;
        }

        if (Swapping::failedRecently($storagePath)) {
            self::updating(stuck: true);
        }

        $lock = @fopen(StorageDir::of($storagePath).'/locks/'.$id.'.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            self::updating();
        }

        try {
            $outcome = (new self(EarlyTranslator::make(), $vendorDir, $storagePath, $id))->settle();
        } catch (Throwable $e) {
            Swapping::failed($storagePath);
            error_log('[extension-manager] an update stopped halfway and could not be finished or undone: '.$e->getMessage());
            self::updating(stuck: true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        if ($outcome === 'waiting') {
            self::updating();
        }

        if ($outcome !== 'gone') {
            self::again();
        }
    }

    /**
     * After finishing or putting back: answer, never carry on booting. This
     * process loaded Composer's autoloader BEFORE it was rebuilt, so its class
     * map is the old one, and booting here would fail on the very classes that
     * were just put right (found on a shared-hosting test forum, 2026-12-02).
     * A page is asked for again at once; anything else gets "updating" and the
     * admin page, or the client, simply tries again.
     */
    protected static function again(): never
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if (($method === 'GET' || $method === 'HEAD') && ! headers_sent()) {
            http_response_code(307);
            header('Location: '.(string) ($_SERVER['REQUEST_URI'] ?? '/'));
            header('Cache-Control: no-store');
            exit;
        }

        self::updating();
    }

    public function __construct(
        protected TranslatorInterface $translator,
        protected string $vendorDir,
        protected string $storagePath,
        protected string $runId,
    ) {
    }

    /**
     * Finish, or put back. Returns 'finished', 'put back', 'gone' (nothing left
     * to finish), or 'waiting' (finished but not yet registered: never expected
     * here, where registering is always allowed).
     */
    public function settle(): string
    {
        $work = new WorkDir($this->translator, $this->storagePath, $this->runId);
        $plan = $this->plan($work->root().'/plan.json');

        if ($plan === null) {
            // The run's files are gone (pruned, or never written): there is nothing to finish or undo.
            Swapping::end($this->storagePath);

            return 'gone';
        }

        ignore_user_abort(true);
        InProcess::raiseLimits();

        $finisher = $this->finisher($work);

        try {
            $done = $finisher->finish($plan, true);
        } catch (Throwable $e) {
            $this->record($e->getMessage(), $finisher->putBack());

            return 'put back';
        }

        return $done['registered'] ? 'finished' : 'waiting';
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
        $composer = $this->composer($base);

        return new SwapFinisher(
            new Swapper($this->translator, new Applier($this->translator, $this->vendorDir, $work->staging(), $work->trash(), $journal), $this->vendorDir),
            new Registrar($this->translator, $base, $work->root(), $composer),
            new Rollback($this->translator, $this->vendorDir, $work->trash(), $journal, $base, $work->root()),
            $this->storagePath,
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
    protected function record(string $error, array $undone): void
    {
        $store = new RunStore($this->translator, StorageDir::of($this->storagePath).'/runs');
        $run = $store->load($this->runId);

        if ($run === null || $run->isFinished()) {
            return;
        }

        $step = 'apply → '.\Flarum\ExtensionManager\Work\ComposerSteps::SWAP;
        $store->save($run->revertedAfter($error, $step, [
            $this->translator->trans('flarum-extension-manager.api.run.failed_during', ['step' => $step, 'error' => $error]),
            $this->translator->trans('flarum-extension-manager.api.run.put_back', ['undone' => implode(', ', $undone) ?: $this->translator->trans('flarum-extension-manager.api.run.nothing_to_undo')]),
        ], time()));
    }

    /**
     * 503 with Retry-After, and the end of the request: the site comes back by
     * itself once the swap is over, so this says so and reloads.
     *
     * Plain English that does not depend on the translator: it is also the
     * answer when building the translator is what failed.
     */
    protected static function updating(bool $stuck = false): never
    {
        if (! headers_sent()) {
            http_response_code(503);
            header('Retry-After: 5');
            header('Cache-Control: no-store');
            header('X-Extension-Manager: '.($stuck ? 'stuck' : 'updating'));
        }

        $message = $stuck
            ? 'An update stopped halfway and could not be finished or undone automatically. The details are in the PHP error log. Running "composer install" in the forum\'s folder puts it right.'
            : 'This forum is being updated. It will be back in a few seconds.';

        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json')) {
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
