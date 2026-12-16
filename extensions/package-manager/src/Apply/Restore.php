<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\Database\Migrator;
use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Work\MigrationLedger;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Put everything back the way it was, once, in one place.
 *
 * Extracted because there are now TWO callers — the admin pressing the
 * button, and the run undoing itself when the site stops answering — and two
 * copies of "put it back" is the last thing this extension should have. The
 * subtle half is not moving the files: it is reconciling Composer's record
 * afterwards, and a second copy that forgot to would leave a site that looks
 * fine and carries a phantom package which is fatal to enable, months later,
 * with nothing pointing back here.
 */
class Restore
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $vendorPath,
        protected string $workDirRoot,
        protected Journal $journal,
        protected SwapFinisher $finisher,
        protected Refresh $refresh,
    ) {
    }

    /** Is there anything saved to put back? */
    public function possible(): bool
    {
        return $this->journal->exists() || is_file($this->workDirRoot.'/composer.lock.before');
    }

    /**
     * @param ?string $why what went wrong; null when an admin asked for it
     * @return array{undone: list<string>, note: ?string}
     */
    public function run(?string $why = null): array
    {
        $this->finisher->refuseUnlessPossible();

        /*
         * The database is checked next, refusing and changing nothing (the
         * guard included) when any migration cannot be reversed, and the
         * version Flarum records goes back. The reversal itself waits for the
         * next request, booted from the restored code. See MigrationLedger.
         */
        $ledger = new MigrationLedger($this->translator, $this->workDirRoot);
        $settings = resolve(SettingsRepositoryInterface::class);
        $version = $settings->get('version');
        $pending = $ledger->prepare(
            $settings,
            resolve(Migrator::class),
            resolve(ExtensionManager::class),
            $this->vendorPath,
            resolve(ConnectionInterface::class)
        );

        // Without a copy from before the update (a run made by 2.1.0-beta.4 or
        // earlier), a failed rebuild can only fall back on the newer autoloader.
        $copied = AutoloaderCopy::taken($this->workDirRoot);

        $this->refresh->due($this->workDirRoot);

        try {
            ['undone' => $undone, 'rebuildError' => $error] = $this->finisher->putBack($why);
        } catch (Throwable $e) {
            // Nothing has moved: the new files keep the version that goes with them.
            if (! $this->finisher->goingBack()) {
                $settings->set('version', $version);
                $ledger->withdraw();
            }

            throw $e;
        }

        if ($pending) {
            array_unshift($undone, $this->translator->trans('flarum-extension-manager.api.restore.migrations_queued'));
        }

        if ($error !== null && ! $copied) {
            return ['undone' => $undone, 'note' => $this->translator->trans('flarum-extension-manager.api.restore.composer_failed', ['error' => $error])];
        }

        $undone[] = $this->translator->trans('flarum-extension-manager.api.restore.'.($error === null ? 'record_put_back' : 'record_from_copy'));
        $note = $this->refresh->run($this->workDirRoot, $undone);

        return ['undone' => $undone, 'note' => $note];
    }
}
