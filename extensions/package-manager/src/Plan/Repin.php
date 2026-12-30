<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Plan;

use Composer\Semver\Constraint\Constraint;
use Composer\Semver\VersionParser;
use Flarum\ExtensionManager\Config\StabilityRule;
use Flarum\ExtensionManager\Work\UpdateCheck;

/**
 * Which pinned requirements an update may raise, and to what.
 *
 * The whole feature exists because pressing Update on a pinned package did
 * nothing and said Finished. `composer update vendor/name` against
 * `"vendor/name": "2.1.1"` answers "Nothing to modify in lock file" and exits
 * 0 — the constraint forbids the move, and nothing anywhere says so.
 *
 * Because the answer edits composer.json, the rules live in one place and are
 * the same whoever is asking — the admin screen or the console:
 *
 *   - **The target comes from this site's own check**, never from the caller.
 *     A version supplied by a client would be an arbitrary string written
 *     straight into composer.json: a short walk to a downgrade, or to a package
 *     nobody chose.
 *   - **Only where the constraint is an exact pin.** Raising a range would be
 *     rewriting a decision nobody asked to change.
 *   - **Never to a release less finished than the forum allows.** A pin
 *     that names a release candidate is itself permission to install one, so
 *     raising `1.2.0` to `1.3.0-RC1` would quietly move a stable forum onto a
 *     release candidate. The stability is judged against composer.json as it
 *     is now, before anything is raised.
 *   - **The site's own spelling is kept.** A forum that writes `v0.3.1` gets
 *     `v0.3.2`, not `0.3.2`: a constraint that changes shape reads as something
 *     nobody did on purpose. Only the `=` of `=0.3.1` goes, which says nothing
 *     the version alone doesn't.
 *
 * Asking is separate from allowing. This says what COULD be raised; the caller
 * still has to have been given permission — `repin: true` from the screen, or
 * `--repin` on the command line.
 */
class Repin
{
    public function __construct(
        protected string $composerJsonPath,
        protected UpdateCheck $updates,
    ) {
    }

    /**
     * The pins standing in the way of updating these packages.
     *
     * @param list<string> $packages
     * @return array<string,array{from:string,to:string}> package => the exact
     *         constraint it is held at, and the version it would have to be
     *         raised to
     */
    public function pins(array $packages): array
    {
        $available = $this->cachedUpdates();
        $newerCore = $this->newerCore($packages);

        // These move together with Flarum, so to the release that goes with the newer one.
        foreach (array_keys($newerCore['conflict'] ?? []) as $package) {
            $available[$package] = ['to' => $newerCore['along'][$package] ?? null];
        }

        $rule = StabilityRule::fromComposerJson($this->composerJsonPath);
        $core = $this->installedCore();
        $out = [];

        foreach ($this->pinned($packages) as $package => $constraint) {
            $to = $available[$package]['to'] ?? null;
            $pin = ltrim($constraint, '= ');

            /*
             * Only a target NEWER than the pin. The check is saved when it
             * runs and an update does not re-run it, so straight after moving
             * to v1.21.3 it still said "→ v1.21.3": --repin "raised" v1.21.3 to
             * v1.21.3 and the run moved nothing (live box, 2026-10-13).
             */
            if (! is_string($to) || version_compare(ltrim($to, 'v'), ltrim($pin, 'v'), '<=')) {
                continue;
            }

            // A check saved before this rule existed, before the forum's
            // minimum-stability was raised, or under another core can still
            // name one.
            if (! $rule->allows($package, $to)
                || ! UpdateCheck::coreRuns($core, is_string($available[$package]['core'] ?? null) ? $available[$package]['core'] : null)) {
                continue;
            }

            $out[$package] = [
                'from' => $constraint,
                'to' => str_starts_with($pin, 'v') && ! str_starts_with($to, 'v') ? 'v'.$to : $to,
            ];
        }

        return $out;
    }

    /**
     * Which of these composer.json holds at an exact version, whether or not
     * the check knows of anything newer. With Flarum among them, one the newer
     * Flarum refuses is only listed when its pin is in the way: see held().
     *
     * A pinned package with no target is one an update CANNOT move: Composer
     * answers "Nothing to modify in lock file" and the run goes green. The
     * console asks this so it can re-check, or refuse, instead of starting it.
     *
     * @param list<string> $packages
     * @return array<string,string> package => its exact constraint
     */
    public function pinned(array $packages): array
    {
        $require = (array) ($this->readJson($this->composerJsonPath)['require'] ?? []);
        $refused = $this->newerCore($packages)['conflict'] ?? [];
        $held = $this->held($packages);
        $out = [];

        foreach ($packages as $package) {
            $constraint = $require[$package] ?? null;

            // One of the refused packages that isn't held moves to the version it is pinned to.
            if (is_string($constraint) && self::isExact($constraint) && (! isset($refused[$package]) || isset($held[$package]))) {
                $out[$package] = $constraint;
            }
        }

        return $out;
    }

    /** One version, as Composer reads it (`1.2.3`, `v1.2.3`, `=1.2`), and no branch. */
    public static function isExact(string $constraint): bool
    {
        try {
            $parsed = (new VersionParser())->parseConstraints($constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }

        return $parsed instanceof Constraint && $parsed->getOperator() === Constraint::STR_OP_EQ && ! UpdateCheck::tracksABranch($parsed->getVersion());
    }

    /**
     * When Flarum is updated: the packages the newer one refuses which
     * composer.json, in `require` or `require-dev`, keeps from the release
     * that goes with it.
     *
     * Only those in pinned() as well can be raised. A range is somebody's
     * decision, and a run writes nothing to `require-dev`.
     *
     * @param list<string> $packages
     * @return array<string,string> package => what composer.json requires
     */
    public function held(array $packages): array
    {
        $core = $this->newerCore($packages);
        $rule = StabilityRule::fromComposerJson($this->composerJsonPath);
        $out = [];

        foreach ($core['conflict'] ?? [] as $package => $refused) {
            $constraint = $rule->requirement($package);
            $to = $core['along'][$package] ?? null;

            // Without a release to go to, changing the requirement would not help.
            if ($constraint === null || ($to === null && array_key_exists($package, $core['along'] ?? []))) {
                continue;
            }

            // An exact version is judged by itself: somebody may have raised it already, to another release that fits.
            if (self::isExact($constraint) ? CoreUpgrade::refuses($refused, ltrim($constraint, '= ')) : $to !== null && ! $rule->admits($package, $to)) {
                $out[$package] = $constraint;
            }
        }

        return $out;
    }

    /**
     * The same answer as {@see pins()}, in the shape a run is recorded with.
     *
     * @param list<string> $packages
     * @return array<string,string>
     */
    public function targetsFor(array $packages): array
    {
        return array_map(fn (array $pin): string => $pin['to'], $this->pins($packages));
    }

    /** @return array<string,mixed> */
    protected function cachedUpdates(): array
    {
        return (array) ($this->updates->cached()['updates'] ?? []);
    }

    /**
     * Flarum's own update, when it is among these packages.
     *
     * @param list<string> $packages
     * @return array<string,mixed>
     */
    public function newerCore(array $packages): array
    {
        return in_array('flarum/core', $packages, true)
            ? (array) ($this->updates->current(dirname($this->composerJsonPath).'/composer.lock')['updates']['flarum/core'] ?? [])
            : [];
    }

    protected function installedCore(): ?string
    {
        $lock = $this->readJson(dirname($this->composerJsonPath).'/composer.lock');

        foreach ((array) ($lock['packages'] ?? []) as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'flarum/core') {
                return (string) ($package['version'] ?? '');
            }
        }

        return null;
    }

    /** @return array<string,mixed> */
    protected function readJson(string $path): array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }
}
