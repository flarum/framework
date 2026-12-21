<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Composer\Autoload\ClassLoader;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Host\EarlyTranslator;
use Flarum\ExtensionManager\Host\FlarumUpdater;
use Flarum\ExtensionManager\Host\Opcache;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Host\UpdaterToken;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\FlarumCommand;
use Flarum\ExtensionManager\Work\InProcess;
use Flarum\ExtensionManager\Work\MigrationLedger;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\Client;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionInterface;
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

    /** How many requests have started settling the run, in its folder. */
    protected const ATTEMPTS = 'settle.attempts';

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

        // bootstrap/web-reset.php only looks in the default storage folder.
        if (PHP_SAPI !== 'cli' && Opcache::webResetPending($marker['storage'])) {
            Opcache::honourWebReset($marker['storage']);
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

            if (Swapping::failedRecently($vendorDir, $current['storage'])) {
                return self::STUCK;
            }

            $attempts = StorageDir::of($current['storage']).'/runs/'.$current['run'].'/'.self::ATTEMPTS;
            $attempt = (int) @file_get_contents($attempts) + 1;
            @file_put_contents($attempts, (string) $attempt);

            // Being killed reaches no catch, so after two of those the next requests wait like after a failure.
            if ($attempt > 2) {
                Swapping::failed($vendorDir, $current['storage']);
            }

            self::reachMoved($vendorDir, $current);
            $self = $make !== null ? $make($current) : new self(EarlyTranslator::make(), $vendorDir, $current['storage'], $current['run']);

            if ($self->overtaken()) {
                Swapping::end($self->translator, $vendorDir);
            } else {
                $self->settle($current['direction'], $attempt);
            }

            Swapping::forgetFailure($vendorDir, $current['storage']);
            @unlink($attempts);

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
     * Classes of the packages this run moves, from this run's own copies: what
     * recovery loads (the translator alone needs core, symfony and illuminate)
     * may be in a package that is away, or half deleted by a move between
     * filesystems.
     *
     * A copy still deleting its source comes first (it is the whole one, see
     * Tree::copyMove()), then the one the swap was heading for, then the rest.
     * PSR-4, then Composer's class map for the few classes outside it, e.g. the
     * stubs of symfony's polyfills. This package's own classes are excluded:
     * the early bootstrap has found a whole copy of them.
     *
     * Also for Composer run in the process that swapped: a package just added is in
     * no map that process has.
     *
     * @param array{run:string, storage:string, direction:string} $marker
     */
    public static function reachMoved(string $vendorDir, array $marker): void
    {
        $storage = StorageDir::of($marker['storage']);
        $root = $storage.'/runs/'.$marker['run'];
        $plan = json_decode((string) @file_get_contents($root.'/plan.json'), true);
        $map = $packages = [];

        foreach ((array) ($plan['changes'] ?? []) as $row) {
            if (! is_array($row) || ! is_string($row['package'] ?? null) || $row['package'] === 'flarum/extension-manager') {
                continue;
            }

            try {
                $change = Change::fromArray($row);
            } catch (Throwable) {
                continue;
            }

            $vendor = $vendorDir.'/'.$change->relativePath();
            $copies = $marker['direction'] === Swapping::BACK
                ? [$storage.'/trash/'.$change->trashName(), $vendor, $root.'/staging/'.$change->relativePath()]
                : [$root.'/staging/'.$change->relativePath(), $vendor, $storage.'/trash/'.$change->trashName()];
            usort($copies, fn (string $a, string $b): int => (int) is_file($b.'/'.Tree::COPIED) <=> (int) is_file($a.'/'.Tree::COPIED));

            $packages[$vendor.'/'] = $copies;

            foreach ($copies as $copy) {
                $manifest = json_decode((string) @file_get_contents($copy.'/composer.json'), true);

                foreach ((array) ($manifest['autoload']['psr-4'] ?? []) as $prefix => $dirs) {
                    foreach ((array) $dirs as $dir) {
                        foreach ($copies as $each) {
                            $map[(string) $prefix][] = rtrim($each.'/'.$dir, '/');
                        }
                    }
                }

                if (is_array($manifest)) {
                    break;
                }
            }
        }

        if ($packages === []) {
            return;
        }

        spl_autoload_register(static function (string $class) use ($map, $packages): void {
            if (str_starts_with($class, 'Flarum\\ExtensionManager\\')) {
                return;
            }

            foreach ($map as $prefix => $dirs) {
                if ($prefix === '' || ! str_starts_with($class, $prefix)) {
                    continue;
                }

                $relative = '/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

                foreach ($dirs as $dir) {
                    if (is_file($dir.$relative)) {
                        require $dir.$relative;

                        return;
                    }
                }
            }

            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                // The map spells vendor/ its own way ("vendor/composer/../symfony/…").
                $mapped = (string) preg_replace('#/[^/]+/\.\.(?=/)#', '', $loader->getClassMap()[$class] ?? '');

                foreach ($packages as $prefix => $copies) {
                    if (! str_starts_with($mapped, $prefix)) {
                        continue;
                    }

                    foreach ($copies as $copy) {
                        if (is_file($file = $copy.'/'.substr($mapped, strlen($prefix)))) {
                            require $file;

                            return;
                        }
                    }
                }
            }
        }, true, true);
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

    /**
     * Whether a later run has started since: only a version of this package that
     * does not know the marker does that, after an undo back to it was cut off at
     * its very end. Settling the old run would put its packages over the later one's.
     */
    protected function overtaken(): bool
    {
        $runs = StorageDir::of($this->storagePath).'/runs/';
        $started = fn (string $file): int => (int) (json_decode((string) @file_get_contents($file), true)['startedAt'] ?? 0);
        $own = $started($runs.$this->runId.'.json');

        return $own > 0 && array_filter(glob($runs.'*.json') ?: [], fn (string $file) => $started($file) > $own) !== [];
    }

    /**
     * @param int $attempt how many requests have tried, this one included. Where
     *        Composer keeps being killed, the third puts everything back without it.
     * @return string 'finished' or 'put back'; throws when neither is possible
     */
    public function settle(string $direction, int $attempt = 1): string
    {
        $compose = $attempt < 3;
        $work = new WorkDir($this->translator, $this->storagePath, $this->runId);
        $plan = $this->plan($work->root().'/plan.json');

        // Going back needs only the journal. Forwards, without the plan nothing can
        // be proven about the tree: keep the guard up.
        if ($plan === null && $direction !== Swapping::BACK) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.read_failed', ['path' => $work->root().'/plan.json']));
        }

        ignore_user_abort(true);
        InProcess::raiseLimits();
        SwapFinisher::preload();

        $finisher = $this->finisher();
        $movesCore = (bool) array_filter((array) $plan, fn (Change $c) => $c->package === 'flarum/core' && $c->op === Change::REPLACE);

        if ($finisher->putBackDone() || $direction === Swapping::BACK) {
            $finisher->resumePutBack($this->translator->trans('flarum-extension-manager.api.run.put_back_resumed'), $compose, fn () => $this->restoreVersion($work->root(), $compose));

            return 'put back';
        }

        if ($movesCore && ! $finisher->bridgeStarted()) {
            $finisher->putBack($this->translator->trans('flarum-extension-manager.api.run.core_swap_put_back'), $compose);

            return 'put back';
        }

        if (! $compose && ! SwapFinisher::newFilesStand($work->root())) {
            $finisher->putBack($this->translator->trans('flarum-extension-manager.api.run.swap_kept_stopping'), false);

            return 'put back';
        }

        try {
            // Its migrations are still to run, and the command line that drove it is gone.
            @unlink($work->root().'/'.Continuation::CLI_DRIVEN);
            $finisher->finishOrPutBack((array) $plan, $movesCore && $compose ? fn () => $this->bridge() : null);
        } catch (Reverted) {
            return 'put back';
        }

        return 'finished';
    }

    /**
     * The put-back may have been cut off before it took the recorded version back.
     *
     * @param bool $must false once it has failed twice: "Update Flarum" is better than a closed forum
     */
    protected function restoreVersion(string $workDir, bool $must): void
    {
        $version = (new MigrationLedger($this->translator, $workDir))->versionBefore();

        if ($version === null) {
            return;
        }

        try {
            $this->database()->table('settings')->where('key', 'version')->update(['value' => $version]);
        } catch (Throwable $e) {
            if ($must) {
                throw $e;
            }

            error_log('[extension-manager] could not record Flarum '.$version.' again: '.$e->getMessage());
        }
    }

    /** Flarum has not booted: the connection its config.php describes, as DatabaseServiceProvider makes it. */
    protected function database(): ConnectionInterface
    {
        $base = dirname($this->vendorDir);
        $config = (array) (((array) (include $base.'/config.php'))['database'] ?? []);

        if (($config['driver'] ?? null) === 'sqlite' && ! file_exists((string) $config['database'])) {
            $config['database'] = $base.'/'.$config['database'];
        }

        $manager = new Manager();
        $manager->addConnection($config);

        return $manager->getConnection();
    }

    /**
     * The database update of a core whose bridge was cut off. Whatever stops it,
     * the forum reopens on the new files: Flarum's own updater is there for the rest.
     */
    protected function bridge(): string
    {
        try {
            $this->migrate(dirname($this->vendorDir));
        } catch (Throwable $e) {
            error_log('[extension-manager] could not finish the database update, Flarum will ask for it (at ?update in maintenance mode): '.$e->getMessage());
        }

        return '';
    }

    protected function migrate(string $base): void
    {
        $composer = $this->composer($base);

        if ($composer->canSpawn()) {
            $result = (new FlarumCommand($this->translator, $base, $composer))->run('migrate', []);

            if ($result['code'] !== 0) {
                throw new RuntimeException(FlarumCommand::excerpt($result['output']));
            }

            return;
        }

        $config = @include $base.'/config.php';
        (new FlarumUpdater($this->translator, new Client(), (string) (((array) $config)['url'] ?? ''), $this->storagePath))->migrate();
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

    protected function finisher(): SwapFinisher
    {
        $base = dirname($this->vendorDir);

        return SwapFinisher::for(
            $this->translator,
            $base,
            $this->vendorDir,
            $this->storagePath,
            $this->runId,
            $this->composer($base),
            fn () => (new Opcache($this->translator))->clear(),
        );
    }

    protected function composer(string $base): ComposerRunner
    {
        return ComposerRunner::forSite($this->translator, $base, $this->storagePath);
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
