<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Plan\Change;

/**
 * Where the old and the new version of a package are while a run moves it, and
 * the files each may hold a class in.
 */
class MovedPackage
{
    /** @var array<string,string> */
    protected array $places;

    /** @var array<int, list<array{string, string, bool}>> by version (1 for the old one): prefix, folder, whether it is PSR-0 */
    protected array $folders;

    protected bool $usesOld;

    /** @param bool|null $usesOld whether this process uses the old version; null for the one it started on */
    public function __construct(
        public readonly Change $change,
        public readonly string $run,
        protected string $vendor,
        string $staged,
        string $trash,
        ?bool $usesOld,
    ) {
        $this->places = ['vendor' => $vendor, 'staged' => $staged, 'trash' => $trash, 'aside' => $trash.'.rolledback'];
        $whole = $this->whole();

        // Half deleted now, it is never whole again, but the marker saying so may go.
        if (is_dir($staged) && ! isset($whole['staged'])) {
            unset($this->places['staged']);
        }

        $this->usesOld = $usesOld ?? (isset($whole['staged']) || ! isset($whole[$change->op === Change::ADD ? 'vendor' : 'trash']));
        $this->folders = [$this->folders($this->locate(false)), $this->folders($this->locate(true))];
    }

    /**
     * The version in use, then the other: a class only that one has, or a package
     * that is only in one of the two sets.
     *
     * @param list<string> $mapped where Composer's class maps have it
     * @return array{list<string>, list<string>}
     */
    public function filesFor(string $class, array $mapped): array
    {
        return [$this->filesIn($this->usesOld, $class, $mapped), $this->filesIn(! $this->usesOld, $class, $mapped)];
    }

    /**
     * @param list<string> $mapped
     * @return list<string>
     */
    protected function filesIn(bool $old, string $class, array $mapped): array
    {
        $files = [];

        foreach ($this->folders[(int) $old] as [$prefix, $folder, $psr0]) {
            if (str_starts_with($class, $prefix)) {
                $files[] = $folder.($psr0 ? $this->psr0($class) : str_replace('\\', '/', substr($class, strlen($prefix)))).'.php';
            }
        }

        // Last: the map may be the other version's. For the few classes outside those
        // folders, e.g. the stubs of symfony's polyfills.
        foreach ($mapped as $file) {
            if (str_starts_with($file, $this->vendor.'/')) {
                $files[] = substr($file, strlen($this->vendor) + 1);
            }
        }

        $copy = $files === [] ? null : $this->locate($old);

        return $copy === null ? [] : array_map(fn (string $file): string => $copy.'/'.$file, $files);
    }

    /** The old version is in vendor/ except while it is in the trash; a put-back leaves the new one aside. */
    protected function locate(bool $old): ?string
    {
        $whole = $this->whole();

        if ($this->change->op === ($old ? Change::ADD : Change::REMOVE)) {
            return null;
        }

        return $this->places[match (true) {
            $old => isset($whole['trash']) ? 'trash' : 'vendor',
            isset($whole['staged']) => 'staged',
            isset($whole['vendor']) && ($this->change->op === Change::ADD || isset($whole['trash'])) => 'vendor',
            default => 'aside',
        }];
    }

    /**
     * The copies there are, without one that a move between filesystems is still
     * deleting: see Tree::copyMove().
     *
     * @return array<string,string>
     */
    protected function whole(): array
    {
        $there = array_filter($this->places, is_dir(...));
        $whole = $there;

        foreach ($there as $place => $copy) {
            if (! is_file($copy.'/'.Tree::COPIED)) {
                continue;
            }

            $from = (string) @file_get_contents($copy.'/'.Tree::COPIED);
            // 2.1.0-beta.1 to 3 did not name the source.
            $unnamed = $place !== 'vendor' ? 'vendor' : (isset($there['staged']) || ! isset($this->places['staged']) ? 'staged' : 'trash');

            foreach ($there as $other => $path) {
                if ($other !== $place && ($from === '' ? $other === $unnamed : Tree::source($path) === $from)) {
                    unset($whole[$other]);
                }
            }
        }

        return $whole;
    }

    /** @return list<array{string, string, bool}> */
    protected function folders(?string $copy): array
    {
        $manifest = $copy === null ? null : json_decode((string) @file_get_contents($copy.'/composer.json'), true);
        $folders = [];

        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach ((array) ($manifest['autoload'][$standard] ?? []) as $prefix => $dirs) {
                foreach ($prefix === '' ? [] : (array) $dirs as $dir) {
                    $folders[] = [(string) $prefix, ltrim(rtrim($dir, '/').'/', '/'), $standard === 'psr-0'];
                }
            }
        }

        return $folders;
    }

    protected function psr0(string $class): string
    {
        $name = (int) strrpos('\\'.$class, '\\');

        return str_replace('\\', '/', substr($class, 0, $name)).str_replace('_', '/', substr($class, $name));
    }
}
