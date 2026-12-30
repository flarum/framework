<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Plan\LockDiff;
use Flarum\Locale\TranslatorInterface;

/**
 * What to tell an admin whose plan needs packages that have nothing to download
 * (LockDiff::withoutDownload()): why it stopped, and the commands to run instead.
 */
class NoDownload
{
    public function __construct(
        protected TranslatorInterface $translator,
        /** 'update', 'install' or 'remove' */
        protected string $mode,
        /** @var list<string> */
        protected array $requested,
        /** @var array<string,string> requirements the run raised, package => version */
        protected array $raised = [],
    ) {
    }

    /**
     * Why, then the commands for what was asked for (not for a dependency the
     * restored manifests may not even name), each on a line of its own, because the
     * error box scrolls rather than wraps.
     *
     * @param array<string,array<string,mixed>> $missing package => its entry in the lock
     */
    public function explain(array $missing): string
    {
        $paths = array_keys(array_filter($missing, LockDiff::isPath(...)));
        $meta = array_keys(array_filter($missing, fn (array $package): bool => ! LockDiff::isPath($package) && ($package['type'] ?? '') === 'metapackage'));
        $git = array_values(array_diff(array_keys($missing), $paths, $meta));
        $commands = static::commands($this->mode, $this->requested, $this->raised);

        $why = implode(' ', array_filter([
            $this->reason('no_download', $git),
            $this->reason('no_download_metapackage', $meta),
            $this->reason('no_download_path', $paths),
            $this->othersCanGoAlone(array_keys($missing)) ? $this->translator->trans('flarum-extension-manager.api.composer.no_download_one_by_one') : null,
            $this->raiseByHand(),
            $this->introduce($commands),
        ]));

        return wordwrap($why, 80)."\n\n".implode("\n", $commands);
    }

    /**
     * The commands that make the change this run was asked for, with the Composer
     * options the run passes that decide what moves. The ones it only passes because
     * it installs the files itself (--no-install, --no-scripts, --no-plugins) are
     * left out.
     *
     * An update or a removal ends with what the run would have done after it. An
     * install doesn't: enabling the new extension does all three.
     *
     * The names were checked against Composer's pattern when the run started
     * (RunStarter::isPackageName()).
     *
     * @param list<string> $requested
     * @param array<string,string> $raised requirements the run raised, package => version
     * @return list<string>
     */
    public static function commands(string $mode, array $requested, array $raised = []): array
    {
        $names = implode(' ', $requested);
        $bundled = implode('', array_map(fn (string $pattern): string => " '$pattern'", Resolver::bundled($requested)));
        $then = ['php flarum migrate', 'php flarum assets:publish', 'php flarum cache:clear'];
        $raised = array_filter($raised, static::isPlain(...));

        return match ($mode) {
            'install' => ["composer require $names"],
            'remove' => ["composer remove $names --no-update-with-dependencies", ...$then],
            default => [
                ...($raised === [] ? [] : ['composer require --no-update '.implode(' ', array_map(fn (string $package, string $version): string => '"'.$package.':'.$version.'"', array_keys($raised), $raised))]),
                "composer update $names$bundled --with-dependencies",
                ...$then,
            ],
        };
    }

    /**
     * Whether a version can be printed inside a shell command. It comes from the
     * package's metadata, and Composer accepts almost anything after a `+`.
     */
    public static function isPlain(string $version): bool
    {
        return preg_match('/^[A-Za-z0-9._+-]+$/D', $version) === 1;
    }

    /** @param list<string> $packages */
    protected function reason(string $key, array $packages): ?string
    {
        return $packages === []
            ? null
            : $this->translator->trans('flarum-extension-manager.api.composer.'.$key, ['packages' => implode(', ', $packages), 'count' => count($packages)]);
    }

    /**
     * Whether some of an "update all" could still be updated without these.
     *
     * @param list<string> $missing
     */
    protected function othersCanGoAlone(array $missing): bool
    {
        return $this->mode === 'update'
            && array_intersect($this->requested, $missing) !== []
            && array_diff($this->requested, $missing) !== [];
    }

    protected function raiseByHand(): ?string
    {
        $byHand = array_keys(array_filter($this->raised, fn (string $version): bool => ! static::isPlain($version)));

        return $byHand === []
            ? null
            : $this->translator->trans('flarum-extension-manager.api.composer.no_download_raise_by_hand', ['packages' => implode(', ', $byHand)]);
    }

    /** @param list<string> $commands */
    protected function introduce(array $commands): string
    {
        $composer = count(array_filter($commands, fn (string $command): bool => str_starts_with($command, 'composer ')));

        return $composer === count($commands)
            ? $this->translator->trans('flarum-extension-manager.api.composer.no_download_way_out', ['count' => $composer])
            : $this->translator->trans('flarum-extension-manager.api.composer.no_download_way_out_then_flarum');
    }
}
