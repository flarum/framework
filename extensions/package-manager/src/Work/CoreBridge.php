<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Apply\Restore;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Host\CompiledCode;
use Flarum\ExtensionManager\Host\CoreVersion;
use Flarum\ExtensionManager\Host\FlarumUpdater;
use Flarum\ExtensionManager\Host\Opcache;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Reverted;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\ClientInterface;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * Brings the database up to date in the SAME request that swapped Flarum itself.
 *
 * Once Flarum's files are newer than its database, every request gets the "Update
 * Flarum" page, the run's own step endpoint included, so neither the finalise
 * phase nor Undo could be reached from the web. Where a process can be started,
 * `php flarum migrate` runs fresh, on the new code; where it can't, Flarum's own
 * updater is asked to. If neither works, this request undoes the update if it can,
 * because no later one could.
 */
class CoreBridge
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected ClientInterface $http,
        protected CompiledCode $code,
        protected string $vendorPath,
        protected string $workDir,
        protected string $storagePath,
        protected string $siteUrl,
        /** @var \Closure(): bool runs `php flarum migrate` in a process of its own; false where the host allows none */
        protected \Closure $spawnMigrate,
        /** @var \Closure(): ?Restore */
        protected \Closure $restore,
    ) {
    }

    /** @param list<Change> $plan */
    public static function neededFor(array $plan): bool
    {
        foreach ($plan as $change) {
            if ($change->package === 'flarum/core' && $change->op === Change::REPLACE) {
                return true;
            }
        }

        return false;
    }

    /** @throws Reverted when the database could not be brought along and the update was undone */
    public function cross(): string
    {
        $db = resolve(ConnectionInterface::class);
        $ledger = new MigrationLedger($this->translator, $this->workDir);
        $ledger->before($db);
        $was = $this->recordedVersion($db);

        // Only a new VERSION puts the forum behind "Update Flarum". Without one (a
        // nightly build to the release it becomes) the finalise phase can still be
        // reached and migrates, and a migrate here could not change the version.
        if ($was !== null && $was === CoreVersion::onDisk($this->vendorPath)) {
            return $this->translator->trans('flarum-extension-manager.api.composer.core_same_version', ['version' => $was]);
        }

        $started = $this->workDir.'/'.SwapFinisher::BRIDGE_STARTED;

        if (@file_put_contents($started, (string) time()) === false) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $started]));
        }

        // migrate saves extensions_enabled again without any extension it can't
        // load. From the table: a queue worker's repository remembers an older list.
        $settings = resolve(SettingsRepositoryInterface::class);
        $enabled = $db->table('settings')->where('key', 'extensions_enabled')->value('value');

        try {
            $this->migrate();
            $now = $this->recordedVersion($db);

            // The database is ahead of the web server's compiled code: close that
            // window at once rather than within opcache's own timer.
            $this->code->resetWeb();

            if ($now === $was) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.core_db_unchanged', ['version' => $was]));
            }

            return $this->translator->trans('flarum-extension-manager.api.composer.core_moved', ['from' => $was, 'to' => $now]);
        } catch (\Throwable $e) {
            $this->recordMigrations($ledger, $db);

            if (is_string($enabled)) {
                $settings->set('extensions_enabled', $enabled);
            }

            $this->undo($e);
        }
    }

    protected function migrate(): void
    {
        if (($this->spawnMigrate)()) {
            return;
        }

        // Flarum's updater answers from a web worker sharing this worker's
        // compiled code, which must be the new core's before it is asked.
        (new Opcache($this->translator))->clear();
        (new FlarumUpdater($this->translator, $this->http, $this->siteUrl, $this->storagePath))->migrate();
    }

    /**
     * What migrate ran before it failed, while the new files and their down steps
     * are still in place: without it Restore reverses nothing, and the old core
     * runs on a partly migrated database.
     */
    protected function recordMigrations(MigrationLedger $ledger, ConnectionInterface $db): void
    {
        try {
            $ledger->after($db, resolve(ExtensionManager::class), $this->vendorPath);
        } catch (\Throwable) {
            // Restore still puts the files and the recorded version back.
        }
    }

    /**
     * Restore refuses when a migration has no down step. The marker then stays
     * `forward`, so nothing later puts the old core over the migrated database:
     * the next request finishes the swap forwards, and Flarum's own updater
     * brings the database the rest of the way.
     */
    protected function undo(\Throwable $e): never
    {
        $restore = ($this->restore)();

        if ($restore === null || ! $restore->possible()) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.core_db_failed', ['error' => $e->getMessage()]));
        }

        $failure = $this->translator->trans('flarum-extension-manager.api.composer.core_db_failed_undone', ['error' => $e->getMessage()]);
        $done = $restore->run($failure);

        throw new Reverted($failure.($done['note'] !== null ? ' '.$done['note'] : ''), $done['undone']);
    }

    /**
     * From the settings table, not SettingsRepositoryInterface: another process or
     * request changes it while this one runs, and the repository keeps every
     * setting it read for the life of the request, or longer behind a cache.
     */
    protected function recordedVersion(ConnectionInterface $db): ?string
    {
        $version = $db->table('settings')->where('key', 'version')->value('value');

        return $version === null ? null : (string) $version;
    }
}
