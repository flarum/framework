<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Plan;

use Flarum\ExtensionManager\Discover\AbandonedList;

/**
 * What changed between two composer.lock files.
 *
 * This is why an update here is cheap. Composer's own install path rebuilds a
 * whole tree; comparing locks says that exactly three packages moved, so exactly
 * three get downloaded and exactly three get replaced. Everything the design
 * claims — a rollback proportional to the change, an apply measured in renames
 * rather than minutes — follows from the plan being this specific.
 *
 * It is also the screen people see before they commit to anything. "Upgrading
 * fof/pwa, and pulling psr/clock in with it, because fof/pwa 2.0.0-beta.4
 * requires it" is a sentence somebody can make a decision about. A progress bar
 * is not.
 */
class LockDiff
{
    /**
     * @param array<string,mixed> $before the current composer.lock, decoded
     * @param array<string,mixed> $after  the lock Composer would write
     * @return list<Change>
     */
    public function between(array $before, array $after): array
    {
        $old = $this->index($before);
        $new = $this->index($after);

        $changes = [];

        foreach ($new as $name => [$version, $ref]) {
            if (! isset($old[$name])) {
                $changes[] = new Change(Change::ADD, $name, null, $version, null, $ref);
                continue;
            }

            [$was, $wasRef] = $old[$name];

            /*
             * A development version is a branch, and a branch moves without
             * its version string changing: `2.x-dev` yesterday and `2.x-dev`
             * today are different code. Compared on the version alone, every
             * nightly after the first planned nothing and said so. The commit
             * is what says whether it moved. Only for these: a tag that points
             * somewhere new is not something an update should act on quietly.
             */
            if ($was !== $version || (Change::isDev($version) && $wasRef !== null && $ref !== null && $wasRef !== $ref)) {
                $changes[] = new Change(Change::REPLACE, $name, $was, $version, $wasRef, $ref);
            }
        }

        foreach ($old as $name => [$version, $ref]) {
            if (! isset($new[$name])) {
                $changes[] = new Change(Change::REMOVE, $name, $version, null, $ref);
            }
        }

        /*
         * Sorted by package name so the plan a user approves is the plan that
         * runs. Composer's ordering is not stable between invocations, and a
         * resumed run re-derives this list and carries on at a saved index — if
         * the order moved, it would redo one package and skip another.
         */
        usort($changes, fn (Change $a, Change $b): int => strcmp($a->package, $b->package));

        return $changes;
    }

    /**
     * Where each changed package can be downloaded from, and what it should
     * hash to.
     *
     * @param array<string,mixed> $after
     * @return array<string,array{url:string,type:string,reference:?string,shasum:?string}>
     */
    public function sources(array $after): array
    {
        $out = [];

        foreach ($this->packages($after) as $package) {
            $dist = $package['dist'] ?? null;

            if (! self::hasArchive($package)) {
                // A source-only package, or a folder on this server: see withoutArchive().
                continue;
            }

            $out[(string) $package['name']] = [
                'url' => (string) $dist['url'],
                'type' => (string) ($dist['type'] ?? 'zip'),
                'reference' => isset($dist['reference']) ? (string) $dist['reference'] : null,
                'shasum' => isset($dist['shasum']) && $dist['shasum'] !== '' ? (string) $dist['shasum'] : null,
            ];
        }

        return $out;
    }

    /**
     * The packages this plan adds or moves that have no archive to download:
     * a git source only (Packagist builds archives for GitHub, GitLab and
     * Bitbucket and nothing else), or a path repository. Each needs an address
     * worked out from its source, or the plan has to stop before anything is
     * downloaded or moved. Left alone, nothing fetched them and apply failed
     * on them with "Nothing staged", putting the whole run back.
     *
     * @param list<Change> $changes
     * @param array<string,mixed> $after
     * @return array<string,array<string,mixed>> package => its entry in the lock, in plan order
     */
    public function withoutArchive(array $changes, array $after): array
    {
        $locked = [];

        foreach ($this->packages($after) as $package) {
            if (isset($package['name'])) {
                $locked[(string) $package['name']] = $package;
            }
        }

        $out = [];

        foreach ($changes as $change) {
            $package = $locked[$change->package] ?? null;

            if ($change->op !== Change::REMOVE && is_array($package) && ! self::hasArchive($package) && ! self::isMetapackage($package)) {
                $out[$change->package] = $package;
            }
        }

        return $out;
    }

    /**
     * The metapackages in a lock: metadata only, with no files in vendor/.
     *
     * @param array<string,mixed> $lock
     * @return list<string>
     */
    public function metapackages(array $lock): array
    {
        return array_values(array_map(
            fn (array $package) => (string) $package['name'],
            array_filter($this->packages($lock), fn (array $package) => isset($package['name']) && self::isMetapackage($package))
        ));
    }

    /** @param array<string,mixed> $package */
    public static function isMetapackage(array $package): bool
    {
        return strtolower((string) ($package['type'] ?? '')) === 'metapackage';
    }

    /** @param array<string,mixed> $package */
    public static function isPath(array $package): bool
    {
        return strtolower((string) ($package['dist']['type'] ?? '')) === 'path';
    }

    /** @param array<string,mixed> $package */
    protected static function hasArchive(array $package): bool
    {
        $dist = $package['dist'] ?? null;

        return is_array($dist) && ! empty($dist['url']) && ! self::isPath($package);
    }

    /**
     * A one-line reason each package is in the plan.
     *
     * "Because you asked for it" and "because something you asked for needs
     * it" are different, and the difference is the whole reason somebody reads
     * this screen. Anything that cannot be attributed says so rather than
     * inventing a plausible cause.
     *
     * @param list<Change> $changes
     * @param array<string,mixed> $after
     * @param list<string> $requested packages the user actually asked to change
     * @return array<string,string>
     */
    public function reasons(array $changes, array $after, array $requested): array
    {
        $requires = [];

        foreach ($this->packages($after) as $package) {
            $requires[(string) $package['name']] = array_keys((array) ($package['require'] ?? []));
        }

        $reasons = [];

        foreach ($changes as $change) {
            if (in_array($change->package, $requested, true)) {
                $reasons[$change->package] = 'you asked for this';
                continue;
            }

            $blamed = null;

            foreach ($requested as $want) {
                if (in_array($change->package, $requires[$want] ?? [], true)) {
                    $blamed = $want;
                    break;
                }
            }

            if ($blamed === null) {
                foreach ($requires as $who => $needs) {
                    if ($who !== $change->package && in_array($change->package, $needs, true)) {
                        $blamed = $who;
                        break;
                    }
                }
            }

            $reasons[$change->package] = $blamed === null
                ? 'pulled in by this update'
                : 'required by '.$blamed;
        }

        return $reasons;
    }

    /**
     * Packages the run leaves unchanged are left out on purpose: they were
     * there before it. A replacement naming the package itself doesn't count.
     *
     * @param list<Change> $changes
     * @param array<string,mixed> $after
     * @param AbandonedList|null $list Flarum's list, which wins over the lock's flags
     * @return list<array{package:string, replacement:?string}> sorted by package
     */
    public function abandoned(array $changes, array $after, ?AbandonedList $list = null): array
    {
        $locked = [];

        foreach ($this->packages($after) as $package) {
            if (isset($package['name'])) {
                $locked[strtolower((string) $package['name'])] = $package;
            }
        }

        $out = [];

        foreach ($changes as $change) {
            if ($change->op === Change::REMOVE) {
                continue;
            }

            if ($list?->has($change->package)) {
                $out[] = ['package' => $change->package, 'replacement' => $list->replacement($change->package)];
                continue;
            }

            $flag = $locked[strtolower($change->package)]['abandoned'] ?? false;

            if (! $flag) {
                continue;
            }

            $replacement = is_string($flag) && trim($flag) !== '' && strtolower(trim($flag)) !== strtolower($change->package)
                ? trim($flag)
                : null;

            if ($replacement === null && $this->unreliableFlag($locked[strtolower($change->package)])) {
                continue;
            }

            $out[] = ['package' => $change->package, 'replacement' => $replacement];
        }

        usort($out, fn (array $a, array $b): int => strcmp($a['package'], $b['package']));

        return $out;
    }

    /**
     * Core's card ignores these too: see ExtensionManager::extensionFromJson().
     *
     * @param array<string,mixed> $package
     */
    protected function unreliableFlag(array $package): bool
    {
        $url = $package['dist']['url'] ?? '';

        return is_string($url) && str_contains($url, 'flarum.org/composer');
    }

    /**
     * @return array<string,array{0:string,1:?string}> package => [version, commit]
     *
     * The commit only for a development version, where it is the only thing
     * that changes; see between(). The archive's reference first, since that
     * is what the fetch phase downloads, then the source's.
     */
    protected function index(array $lock): array
    {
        $out = [];

        foreach ($this->packages($lock) as $package) {
            if (isset($package['name'], $package['version'])) {
                $version = (string) $package['version'];
                $ref = $package['dist']['reference'] ?? $package['source']['reference'] ?? null;

                $out[(string) $package['name']] = [$version, Change::isDev($version) && is_string($ref) && $ref !== '' ? $ref : null];
            }
        }

        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     *
     * Both sections, because a dev dependency that moves still changes what is
     * on disk, and a plan that omitted it would be wrong about what it is about
     * to do.
     */
    protected function packages(array $lock): array
    {
        return array_merge(
            array_values((array) ($lock['packages'] ?? [])),
            array_values((array) ($lock['packages-dev'] ?? []))
        );
    }
}
