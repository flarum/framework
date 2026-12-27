<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\ExtensionManager\Host\Opcache;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\FlarumCommand;
use Flarum\ExtensionManager\Work\StaleCache;
use Flarum\Locale\TranslatorInterface;
use Throwable;

/**
 * Makes the forum serve what was just put back.
 *
 * Needs a booted Flarum, so when the put-back was cut off and Run\Unfinished
 * carried it on, this is still due: PendingUndo does it then.
 */
class Refresh
{
    public const DUE = 'refresh.due';

    /** One that the host keeps killing is not started over by every later request. */
    protected const ATTEMPTS = 3;

    public function __construct(
        protected TranslatorInterface $translator,
        protected string $basePath,
        protected string $storagePath,
        protected ComposerRunner $composer,
    ) {
    }

    public function due(string $workDir): void
    {
        @file_put_contents($workDir.'/'.self::DUE, '0');
    }

    public static function isDue(string $workDir): bool
    {
        return is_file($workDir.'/'.self::DUE);
    }

    /**
     * Published assets and caches live outside vendor/, so they are still the
     * newer version's. Same commands, same order, same runner as the update's finish.
     *
     * @param list<string> $undone appended to as each one succeeds
     * @return string|null what is left to do by hand
     */
    public function run(string $workDir, array &$undone): ?string
    {
        $due = $workDir.'/'.self::DUE;
        $attempt = (int) @file_get_contents($due) + 1;
        $attempt < self::ATTEMPTS ? @file_put_contents($due, (string) $attempt) : @unlink($due);

        $left = $this->refresh($undone);
        @unlink($due);

        return $left;
    }

    /** @param list<string> $undone */
    protected function refresh(array &$undone): ?string
    {
        if (! is_file($this->basePath.'/flarum')) {
            return null;   // not a forum (the tests' trees)
        }

        /*
         * In-process, the formatter is FORGOTTEN, not rebuilt. This request
         * booted the version being rolled back, so building the formatter
         * here would bake that version's extenders into the cache the older
         * code then renders with. Forgotten, the next request — running the
         * restored code — builds it from the right ones. Publishing assets and
         * clearing caches only copy and delete files, so they are safe here.
         */
        // A root-owned cache would fail cache:clear below; see StaleCache.
        $setAside = StaleCache::describe(StaleCache::setAside($this->storagePath), $this->translator);
        if ($setAside !== '') {
            $undone[] = $setAside;
        }

        $flarum = new FlarumCommand($this->translator, $this->basePath, $this->composer);
        $inProcess = ! $this->composer->processes();
        $commands = [
            ['assets:publish', []],
            ['cache:clear', []],
            ['extension-manager:repair-formatter', $inProcess ? ['--flush-only' => true] : []],
            // Or the browser keeps the undone version's JavaScript and strings.
            ['extension-manager:rebuild-assets', $inProcess ? ['--mark-dirty' => true] : []],
        ];

        foreach ($commands as [$command, $options]) {
            try {
                $result = $flarum->run($command, $options);
            } catch (Throwable $e) {
                $result = ['code' => 1, 'output' => $e->getMessage()];
            }

            if ($result['code'] !== 0) {
                return $this->translator->trans('flarum-extension-manager.api.restore.command_failed', ['command' => $command])
                    ."\n".FlarumCommand::excerpt($result['output']);
            }
        }

        $undone[] = $this->translator->trans('flarum-extension-manager.api.restore.assets_rebuilt');

        // The web server may still run the newer version's compiled files.
        $undone[] = (new Opcache($this->translator))->clear()['why'];

        return null;
    }
}
