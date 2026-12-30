<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Refresh;
use Flarum\ExtensionManager\Apply\Restore;
use Flarum\ExtensionManager\Apply\Rollback;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Apply\Swapper;
use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Discover\AbandonedList;
use Flarum\ExtensionManager\Host\CompiledCode;
use Flarum\ExtensionManager\Host\Opcache;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Prune\Pruner;
use Flarum\ExtensionManager\Prune\Retention;
use Flarum\ExtensionManager\Run\NotYet;
use Flarum\ExtensionManager\Run\Reverted;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\Steps;
use Flarum\ExtensionManager\Run\SwapRecord;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\ClientInterface;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * A real update, broken into pieces small enough that no single one needs a long
 * request.
 *
 * It says what the units are and in what order; the work itself is in the
 * classes it builds.
 *
 * Every doItem() has to be safe to run twice: progress is saved AFTER the work,
 * so a process killed in between is asked for the same item again on resume.
 */
class ComposerSteps implements Steps
{
    public const SWAP = 'put the new files in place';

    public const BRIDGE_STARTED = SwapFinisher::BRIDGE_STARTED;

    protected ?CompiledCode $compiledCode = null;

    public function __construct(
        protected TranslatorInterface $translator,
        protected string $installPath,
        protected string $workDir,
        protected ComposerRunner $composer,
        protected Fetcher $fetcher,
        protected Applier $applier,
        protected Journal $journal,
        protected ClientInterface $http,
        /** @var list<string> the packages the user asked to change */
        protected array $requested = [],
        /** 'update', 'install' for something new, or 'remove' to take one out */
        protected string $mode = 'update',
        // Without these, what needs them reports "not checked", never "fine".
        protected string $vendorPath = '',
        protected string $storagePath = '',
        protected string $siteUrl = '',
        /**
         * Exact requirements this run may raise, package => version. Never
         * inferred: the admin was shown each one.
         *
         * @var array<string,string>
         */
        protected array $repin = [],
        /** @var (\Closure(): AbandonedList)|null */
        protected ?\Closure $abandonedList = null,
        protected ?string $core = null,
    ) {
    }

    public function itemsFor(string $phase, Run $run): array
    {
        return match ($phase) {
            'plan' => ['check the site', 'work out what changes', 'check file permissions'],
            'fetch' => array_map(fn (Change $c): string => $c->package, $this->planFile()->downloadable()),
            // One item: see Apply\Swapper for why the swaps are not spread over steps.
            'apply' => $this->planFile()->changes() === [] ? [] : [self::SWAP],
            // Nothing to finish when nothing moved. Otherwise the trash is tidied last:
            // an update about to be undone must not have its housekeeping run first.
            'finalise' => $this->planFile()->exists() && $this->planFile()->changes() === []
                ? []
                : ['register', 'migrations', 'assets', 'caches', 'code cache', 'other extensions', 'check the site again', 'tidy the trash'],
            default => [],
        };
    }

    public function doItem(string $phase, string $item, Run $run): ?string
    {
        $finisher = $this->finisher();

        // Whoever drives this run, the command line included, which no guard stops.
        if ($finisher->goingBack()) {
            $why = $this->translator->trans('flarum-extension-manager.api.run.put_back_resumed');

            throw new Reverted($why, $finisher->resumePutBack($why, true, fn () => (new MigrationLedger($this->translator, $this->workDir))->restoreVersion(resolve(SettingsRepositoryInterface::class))));
        }

        if (! in_array($phase, SavedManifests::BEFORE_LOCK_STAYS, true)) {
            return $this->item($phase, $item, $run);
        }

        try {
            return $this->item($phase, $item, $run);
        } catch (NotYet|Reverted $e) {
            // Not a failure, or one that has already put everything back.
            throw $e;
        } catch (\Throwable $e) {
            // Until the packages have moved, the manifests the plan wrote describe a
            // site that doesn't exist yet: left in place, the next run would plan
            // nothing and the update check would call the site up to date. Not once the
            // new files stand, or while the guard is up: the next request then finishes
            // the swap by the new lock.
            if (! SwapFinisher::newFilesStand($this->workDir) && ! $finisher->guarding()) {
                SavedManifests::restore($this->workDir, $this->installPath);
            }

            throw $e;
        }
    }

    protected function item(string $phase, string $item, Run $run): ?string
    {
        return match ($phase) {
            'plan' => match ($item) {
                'check the site' => $this->siteCheck()->before(),
                'check file permissions' => $this->checkPermissions(),
                default => $this->resolver()->resolve(),
            },
            'fetch' => $this->fetchOne($item),
            'apply' => $this->swap(),
            'finalise' => $this->finalise($item, $run),
            default => null,
        };
    }

    protected function fetchOne(string $package): string
    {
        $source = $this->planFile()->source($package);

        if ($source === null) {
            throw new RuntimeException(
                $this->translator->trans('flarum-extension-manager.api.composer.no_archive', ['package' => $package])
            );
        }

        $this->fetcher->fetch($package, $source);

        return $this->translator->trans('flarum-extension-manager.api.composer.downloaded', ['package' => $package]);
    }

    /**
     * Every package swapped, the autoloader rebuilt and, for a core that moved,
     * the database brought up to date, all in ONE step and in that order, before
     * the forum reopens. Requests meanwhile get "being updated" (Run\Unfinished).
     * A failure puts everything back. Once the core bridge has started only its own
     * Restore does, which reverses the database too; if that refuses, the guard
     * stays up and the next request finishes forwards.
     */
    protected function swap(): string
    {
        $plan = $this->planFile()->changes();
        $finisher = $this->finisher();

        if ($finisher->guardRemoved()) {
            $finisher->abandon();

            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.run.repaired_by_hand'));
        }

        // Composer would run in here after the swap, on whatever this process loaded
        // before it. A request of the admin page has loaded none of it.
        if (PHP_SAPI === 'cli' && $this->composer->inProcess() && ! $this->registrar()->isRegistered()) {
            $this->needsFreshCode();
        }

        $this->pins()->raise();

        // Registration runs in this process after the swap: load our own classes
        // first, so a run that replaces this package never mixes two versions of them.
        SwapFinisher::preload();

        $result = $finisher->finishOrPutBack($plan, CoreBridge::neededFor($plan) ? fn (): string => $this->bridgeCore() : null);

        $notes = [$this->translator->trans('flarum-extension-manager.api.composer.swapped', ['count' => count($plan)])];

        if ($result['prunedFiles']) {
            $notes[] = $this->translator->trans('flarum-extension-manager.api.composer.autoload_files_pruned');
        }

        $notes[] = $this->translator->trans('flarum-extension-manager.api.composer.registered');

        if ($result['bridged'] !== null) {
            $notes[] = $result['bridged'];
        }

        return implode('. ', $notes);
    }

    protected function vendor(): string
    {
        return $this->vendorPath !== '' ? $this->vendorPath : $this->installPath.'/vendor';
    }

    protected function finisher(): SwapFinisher
    {
        $vendor = $this->vendor();

        return new SwapFinisher(
            $this->translator,
            new Swapper($this->translator, $this->applier, $vendor),
            $this->registrar(),
            new Rollback($this->translator, $vendor, StorageDir::of($this->storagePath).'/trash', $this->journal, $this->installPath, $this->workDir),
            SwapRecord::for($this->translator, $this->storagePath, $vendor, basename($this->workDir)),
            $vendor,
            $this->workDir,
            $this->storagePath,
            fn () => $this->compiledCode()->drop(),
        );
    }

    protected function registrar(): Registrar
    {
        return new Registrar($this->translator, $this->installPath, $this->workDir, $this->composer);
    }

    /**
     * Remove rollback copies no rollback can reach any more.
     *
     * Never fails the run: the update is finished and verified by now, and the
     * nightly prune picks up what is left. The time budget keeps a host that cuts
     * requests at 30 seconds from killing this step.
     */
    protected function tidyTrash(): string
    {
        if ($this->storagePath === '') {
            return $this->translator->trans('flarum-extension-manager.api.composer.tidy_no_storage');
        }

        try {
            $dir = StorageDir::of($this->storagePath);
            $summary = (new Pruner($this->translator, $dir, new Retention($dir)))->prune('finished update', 10.0);
        } catch (\Throwable $e) {
            return $this->translator->trans('flarum-extension-manager.api.composer.tidy_left', ['error' => $e->getMessage()]);
        }

        if ($summary['removed'] === 0) {
            return $this->translator->trans('flarum-extension-manager.api.composer.tidy_nothing');
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.tidy_removed', ['count' => $summary['removed'], 'size' => Pruner::human((int) $summary['freed'])])
            .($summary['complete'] ? '' : ' '.$this->translator->trans('flarum-extension-manager.api.composer.tidy_rest_tonight'));
    }

    protected function finalise(string $item, Run $run): string
    {
        return match ($item) {
            'register' => $this->register(),
            'migrations' => $this->migrate(),
            'assets' => $this->flarum('assets:publish', $this->translator->trans('flarum-extension-manager.api.composer.assets_published')),
            'caches' => $this->clearCaches(),
            'check the site again' => $this->verify($run),
            'tidy the trash' => $this->tidyTrash(),
            'code cache' => $this->codeCache(),
            'other extensions' => $this->afterUpdate(),
            default => $this->translator->trans('flarum-extension-manager.api.composer.nothing_to_do'),
        };
    }

    protected function afterUpdate(): string
    {
        $this->needsFreshCode();

        return (new AfterUpdate($this->translator, $this->workDir, $this->flarumCommand()))->next();
    }

    protected function flarumCommand(): FlarumCommand
    {
        return new FlarumCommand($this->translator, $this->installPath, $this->composer);
    }

    /**
     * Clear Flarum's caches, and leave the formatter able to render.
     *
     * `cache:clear` deletes the generated storage/formatter/Renderer_<hash>.php, but
     * a cached renderer that names it can outlive it, and before Flarum 2.1 every
     * post then failed to render. The repair command rebuilds both together.
     */
    protected function clearCaches(): string
    {
        // A cache left root-owned (a `php flarum cache:clear` run as root while
        // this run waited) would fail the clear below; see StaleCache.
        $setAside = StaleCache::describe(StaleCache::setAside($this->storagePath), $this->translator);

        $this->flarum('cache:clear', 'cleared');
        $this->flarum('extension-manager:repair-formatter', 'formatter rebuilt');
        // Before Flarum 2.0.0, cache:clear leaves the compiled bundles as they
        // were: the update's new screen never reached the browser.
        $this->needsFreshCode();
        $rebuilt = $this->flarumCommand()->run('extension-manager:rebuild-assets');
        $warnings = array_values(array_filter(
            array_map('trim', explode("\n", (string) $rebuilt['output'])),
            fn (string $line): bool => str_starts_with($line, 'Warning:')
        ));

        return $this->translator->trans('flarum-extension-manager.api.composer.caches_cleared')
            .($setAside === '' ? '' : '. '.$setAside)
            .($warnings === [] ? '' : '. '.implode(' ', $warnings));
    }

    /** Whether this update broke the site; if so, puts it back and says why. */
    protected function verify(Run $run): string
    {
        $result = $this->siteCheck()->after($run);

        if (! $result['broken']) {
            return $result['note'];
        }

        $restore = $this->restore();

        if ($restore === null || ! $restore->possible()) {
            throw new RuntimeException(
                $this->translator->trans('flarum-extension-manager.api.composer.broke_site_no_restore').' '.$result['note']
            );
        }

        // Putting it back runs Composer, which must not happen in-process
        // inside a long-lived process holding the update's classes.
        $this->needsFreshCode();

        $message = $this->translator->trans('flarum-extension-manager.api.composer.broke_site_restored').' '.$result['note'];
        $done = $restore->run($message);

        if ($done['note'] !== null) {
            $message .= ' '.$done['note'];
        }

        throw new Reverted($message, $done['undone']);
    }

    protected function restore(): ?Restore
    {
        if ($this->vendorPath === '' || $this->storagePath === '') {
            return null;
        }

        return new Restore(
            $this->translator,
            $this->vendorPath,
            $this->workDir,
            $this->journal,
            $this->finisher(),
            new Refresh($this->translator, $this->installPath, $this->storagePath, $this->composer)
        );
    }

    protected function codeCache(): string
    {
        return $this->compiledCode()->waitUntilLive();
    }

    /**
     * Refuse before anything is downloaded or moved if the run would hit a file
     * it cannot change. Skipped, not passed, when the paths were never supplied.
     */
    protected function checkPermissions(): string
    {
        if ($this->vendorPath === '' || $this->storagePath === '') {
            return $this->translator->trans('flarum-extension-manager.api.composer.permissions_not_checked');
        }

        // A root-owned cache is moved aside rather than refused; see StaleCache.
        $setAside = StaleCache::describe(StaleCache::setAside($this->storagePath), $this->translator);

        $permissions = new Permissions($this->translator, $this->installPath, $this->vendorPath, $this->storagePath);
        $blocked = $permissions->blocked($this->planFile()->changes());

        if ($blocked !== []) {
            // The resolve has already rewritten these. doItem() puts them back
            // on the way out, so the refusal's "Nothing was changed" is true.
            throw new RuntimeException($permissions->explain($blocked));
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.permissions_ok').($setAside !== '' ? '. '.$setAside : '').$this->copyWarning();
    }

    /**
     * The swap is renames only when the run's folder and vendor/ share a
     * filesystem; otherwise every package is copied while the forum answers
     * "being updated" (common with Docker volumes). Said up front.
     */
    protected function copyWarning(): string
    {
        $here = @stat($this->workDir);
        $vendor = @stat($this->vendor());

        return is_array($here) && is_array($vendor) && $here['dev'] !== $vendor['dev']
            ? '. '.$this->translator->trans('flarum-extension-manager.api.composer.swap_copies')
            : '';
    }

    /**
     * The swap registers in its own step; this checks that it did, registering
     * only if a run reached here without it, and ends that run's marker.
     */
    protected function register(): string
    {
        $registrar = $this->registrar();

        if (! $registrar->isRegistered()) {
            $this->needsFreshCode();
            $this->pins()->raise();
            $registrar->register();
            $this->compiledCode()->drop();
        }

        if ((Swapping::read($this->vendor())['run'] ?? null) === basename($this->workDir)) {
            Swapping::end($this->translator, $this->vendor());
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.registered');
    }

    /** `flarum migrate`, writing down what it ran so undo can reverse it. See MigrationLedger. */
    protected function migrate(): string
    {
        $ledger = new MigrationLedger($this->translator, $this->workDir);
        $db = resolve(ConnectionInterface::class);

        $ledger->before($db);
        $this->flarum('migrate', 'migrations run');
        $added = $ledger->after($db, resolve(ExtensionManager::class), $this->vendorPath);

        return $added === [] ? $this->translator->trans('flarum-extension-manager.api.composer.migrations_none') : $this->translator->trans('flarum-extension-manager.api.composer.migrations_run', ['count' => count($added)]);
    }

    /**
     * Runs a Flarum command on the new code: in a process of its own where the host
     * allows one, otherwise in this request once needsFreshCode() has made sure it
     * started after the swap. In the request that replaced the files it would load a
     * half-old, half-new class map.
     */
    protected function flarum(string $command, string $note): string
    {
        $this->needsFreshCode();

        $result = $this->flarumCommand()->run($command);

        if ($result['code'] !== 0) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.flarum_command_failed', ['command' => $command])."\n".FlarumCommand::excerpt($result['output']));
        }

        return $note;
    }

    /**
     * Wait for a fresh request before running post-swap code in this process.
     * A no-op wherever a subprocess does the work.
     */
    protected function needsFreshCode(): void
    {
        if (! $this->composer->canSpawn()) {
            (new FreshCode($this->translator, $this->workDir, $this->installPath, new Opcache($this->translator)))->ensure();
        }
    }

    protected function planFile(): PlanFile
    {
        return new PlanFile($this->translator, $this->workDir);
    }

    protected function pins(): PinnedRequirements
    {
        return new PinnedRequirements(
            $this->translator,
            $this->installPath.'/composer.json',
            $this->requested,
            $this->mode === 'update' ? $this->repin : [],
        );
    }

    protected function resolver(): Resolver
    {
        return new Resolver(
            $this->translator,
            $this->installPath,
            $this->workDir,
            $this->composer,
            $this->planFile(),
            $this->pins(),
            $this->requested,
            $this->mode,
            $this->abandonedList,
            $this->core,
        );
    }

    protected function siteCheck(): SiteCheck
    {
        return new SiteCheck(
            $this->translator,
            $this->http,
            $this->compiledCode(),
            $this->installPath,
            $this->vendor(),
            $this->workDir,
            $this->storagePath,
            $this->siteUrl,
        );
    }

    protected function compiledCode(): CompiledCode
    {
        return $this->compiledCode ??= new CompiledCode($this->translator, $this->http, $this->installPath, $this->storagePath, $this->siteUrl);
    }

    protected function bridgeCore(): string
    {
        return (new CoreBridge(
            $this->translator,
            $this->http,
            $this->compiledCode(),
            $this->vendor(),
            $this->workDir,
            $this->storagePath,
            $this->siteUrl,
            function (): bool {
                if (! $this->composer->canSpawn()) {
                    return false;
                }

                $this->flarum('migrate', '');

                return true;
            },
            fn (): ?Restore => $this->restore(),
        ))->cross();
    }
}
