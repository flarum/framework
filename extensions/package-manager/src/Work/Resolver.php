<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Composer\Semver\Semver;
use Flarum\ExtensionManager\Discover\AbandonedList;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Plan\LockDiff;
use Flarum\ExtensionManager\Run\NotYet;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * Asks Composer what would change, and writes it down as the run's plan.
 *
 * Always with `--no-install`, which leaves vendor/ alone: the run downloads and
 * swaps the packages itself.
 */
class Resolver
{
    /**
     * How many times a resolve killed by the host is tried. Each attempt keeps
     * what it downloaded: a cold in-process resolve of a large forum was
     * measured at 144 seconds and a warm one at 27, so a host that cuts requests
     * at 30 seconds gets there in about five.
     */
    protected const ATTEMPTS = 6;

    public function __construct(
        protected TranslatorInterface $translator,
        protected string $installPath,
        protected string $workDir,
        protected ComposerRunner $composer,
        protected PlanFile $plan,
        protected PinnedRequirements $pins,
        /** @var list<string> */
        protected array $requested,
        /** 'update', 'install' or 'remove' */
        protected string $mode,
        /** @var (\Closure(): AbandonedList)|null */
        protected ?\Closure $abandonedList = null,
        /** The version Flarum has to reach, or null to take what Composer finds */
        protected ?string $core = null,
    ) {
    }

    public function resolve(): string
    {
        // Before Composer rewrites them: without these copies there is no way back
        // to the site's own record of itself. A retry starts from them too.
        SavedManifests::startFrom($this->translator, $this->workDir, $this->installPath);

        $before = $this->readJson($this->workDir.'/composer.lock.before');
        $inProcess = $this->composer->inProcess();

        if ($inProcess) {
            $this->refuseIfGitIsNeeded();
        }

        $raised = $this->pins->raise();
        $result = $inProcess ? $this->runInProcess($this->arguments()) : $this->composer->run($this->arguments());
        $after = $this->readJson($this->installPath.'/composer.lock');

        if ($result['code'] !== 0 && ! $this->removed($before, $after)) {
            throw new RuntimeException($this->failure($result['output'], $before));
        }

        $outOfReach = $this->coreOutOfReach();

        if ($outOfReach !== null && $this->coreIn($before) === $this->coreIn($after)) {
            throw new RuntimeException($this->failure($outOfReach, $before));
        }

        $diff = new LockDiff();
        $changes = $diff->between($before, $after);
        $missing = $diff->withoutDownload($changes, $after);

        // Before anything is downloaded: the plan can't be applied without them.
        if ($missing !== []) {
            throw new RuntimeException((new NoDownload($this->translator, $this->mode, $this->requested, $this->pins->raised()))->explain($missing));
        }

        $abandoned = $diff->abandoned($changes, $after, $this->abandonedList ? ($this->abandonedList)() : null);

        $this->plan->save([
            'changes' => array_map(fn (Change $c): array => $c->toArray(), $changes),
            'sources' => $diff->sources($after),
            'reasons' => $diff->reasons($changes, $after, $this->requested),
            'abandoned' => $abandoned,
            // What Composer wrote, for RunStore to tell whether they have changed since.
            'manifests' => SavedManifests::hashes($this->installPath),
        ]);

        $note = $changes === [] ? $this->nothingChanged() : $this->describe($changes, $raised, $abandoned);

        return $outOfReach === null ? $note : $note.'. '.$outOfReach;
    }

    protected function refuseIfGitIsNeeded(): void
    {
        $needsGit = new NeedsGit($this->translator, $this->installPath, $this->composer->composerHome());
        $blockers = $needsGit->blockers();

        if ($blockers !== []) {
            throw new RuntimeException($needsGit->explain($blockers));
        }
    }

    /** @return list<string> */
    protected function arguments(): array
    {
        return match ($this->mode) {
            // Not `update`, which does nothing for a package that isn't installed, and exits 0.
            'install' => ['require', ...$this->requested, '--no-install', '--no-scripts'],
            // Composer's default also updates what the removed package depended on,
            // which would move a library it shared with another extension.
            'remove' => ['remove', ...$this->requested, '--no-install', '--no-scripts', '--no-update-with-dependencies'],
            // Not `--with-all-dependencies`, which also moves the site's own
            // requirements: updating one extension moved 25 unrelated packages.
            default => ['update', ...$this->requested, ...static::bundled($this->requested), '--with-dependencies', '--no-install', ...$this->coreVersion()],
        };
    }

    /**
     * Without it, Composer leaves a Flarum that something holds back where it is
     * and exits 0. With it, Composer refuses and names what is in the way.
     * Exact, because `>=` lets a site that allows pre-releases jump to one instead.
     *
     * @return list<string>
     */
    protected function coreVersion(): array
    {
        return $this->core === null || $this->coreOutOfReach() !== null ? [] : ["--with=flarum/core:$this->core"];
    }

    /**
     * Why composer.json rules out the version Flarum has to reach, or null. Composer
     * refuses a `--with` outside it, and a forum on `~2.1.0` still gets its patches.
     */
    protected function coreOutOfReach(): ?string
    {
        $constraint = $this->readJson($this->installPath.'/composer.json')['require']['flarum/core'] ?? null;

        if ($this->core === null || ! is_string($constraint) || Semver::satisfies($this->core, $constraint)) {
            return null;
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.core_out_of_reach', ['constraint' => $constraint, 'version' => $this->core]);
    }

    /** @param array<string,mixed> $lock */
    protected function coreIn(array $lock): string
    {
        return array_column((array) ($lock['packages'] ?? []), 'version', 'name')['flarum/core'] ?? '?';
    }

    /**
     * What may move with Flarum itself. A newer core can conflict with a bundled
     * extension's older release, and Composer never unlocks a package for a
     * conflict, only for a requirement.
     *
     * @param list<string> $requested
     * @return list<string>
     */
    public static function bundled(array $requested): array
    {
        return in_array('flarum/core', $requested, true) ? ['flarum/*'] : [];
    }

    /**
     * Whether a removal happened, whatever Composer's exit code says: with
     * `--no-install` it does the work, finds the package still in vendor/, where
     * it was told to leave it, and exits 1.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     */
    protected function removed(array $before, array $after): bool
    {
        if ($this->mode !== 'remove' || $this->requested === []) {
            return false;
        }

        $names = fn (array $lock): array => array_column((array) ($lock['packages'] ?? []), 'name');

        return array_diff($this->requested, $names($before)) === []
            && array_intersect($this->requested, $names($after)) === [];
    }

    protected function nothingChanged(): string
    {
        return match ($this->mode) {
            'install' => $this->translator->trans('flarum-extension-manager.api.composer.nothing_changed_install'),
            'remove' => $this->translator->trans('flarum-extension-manager.api.composer.nothing_changed_remove'),
            default => $this->pins->whyNothingMoved(),
        };
    }

    /**
     * @param list<Change> $changes
     * @param list<string> $raised
     * @param list<array{package:string, replacement:?string}> $abandoned
     */
    protected function describe(array $changes, array $raised, array $abandoned): string
    {
        $shown = array_map(fn (Change $c): string => $c->describe($this->translator), array_slice($changes, 0, 5));
        $note = $this->translator->trans('flarum-extension-manager.api.composer.will_change', ['count' => count($changes), 'list' => implode(', ', $shown)])
            .(count($changes) > 5 ? $this->translator->trans('flarum-extension-manager.api.composer.and_more', ['count' => count($changes) - 5]) : '');

        $note = $raised === [] ? $note : implode('; ', $raised).'. '.$note;

        return $abandoned === [] ? $note : $note.'. '.$this->abandonedNote($abandoned);
    }

    /** @param list<array{package:string, replacement:?string}> $abandoned */
    protected function abandonedNote(array $abandoned): string
    {
        return implode(' ', array_map(
            fn (array $a): string => $a['replacement'] !== null
                ? $this->translator->trans('flarum-extension-manager.api.composer.abandoned_replaced', ['package' => $a['package'], 'replacement' => $a['replacement']])
                : $this->translator->trans('flarum-extension-manager.api.composer.abandoned_no_replacement', ['package' => $a['package']]),
            $abandoned
        ));
    }

    /**
     * With Composer's own words: they say which constraint could not be satisfied.
     *
     * @param array<string,mixed> $before the lock the resolve started from
     */
    protected function failure(string $output, array $before): string
    {
        $blocked = static::blockedAsAbandoned($output);

        $why = $blocked === []
            ? $this->unresolved($before)
            : $this->translator->trans('flarum-extension-manager.api.composer.abandoned_blocked', [
                'count' => count($blocked),
                'packages' => implode(', ', $blocked),
                'mode' => $this->mode,
                'setting' => static::abandonedIgnoreKey($this->readJson($this->installPath.'/composer.json')),
            ]);

        // The error box doesn't wrap, so Composer's lines keep their exact text; this one is ours.
        return wordwrap($why, 80)."\n".$output;
    }

    /** @param array<string,mixed> $before */
    protected function unresolved(array $before): string
    {
        if ($this->core === null) {
            return $this->translator->trans('flarum-extension-manager.api.composer.resolve_failed');
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.core_held_back', [
            'installed' => $this->coreIn($before),
            'version' => $this->core,
        ]);
    }

    /**
     * Composer reads the older `audit.*` settings only while `policy.abandoned`
     * is absent (AbandonedPolicyConfig::fromRawConfig()). Pointing a forum that
     * uses them at `policy.abandoned.ignore` would switch the block off for
     * every package, not just the one listed.
     *
     * @param array<string,mixed> $composerJson
     */
    public static function abandonedIgnoreKey(array $composerJson): string
    {
        $config = (array) ($composerJson['config'] ?? []);

        return ! isset($config['policy']['abandoned']) && ! empty($config['audit'])
            ? 'config.audit.ignore-abandoned'
            : 'config.policy.abandoned.ignore';
    }

    /**
     * Composer's wording when the abandoned block removes every version a
     * requirement allows: "found a/b[1.0] but these were not loaded, because
     * they are abandoned".
     *
     * @return list<string>
     */
    public static function blockedAsAbandoned(string $output): array
    {
        preg_match_all(
            '~found ([a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*)\[[^\]]*\] but these were not loaded, because they are abandoned\b~i',
            $output,
            $m
        );

        $names = array_unique($m[1]);
        sort($names);

        return $names;
    }

    /**
     * The resolve inside this request, which the host may kill before Composer
     * finishes: a time limit that can't be lifted, or a proxy that gives up.
     * That is not a failure of the update.
     *
     *   - A shutdown function puts the manifests back as the request dies. A kill
     *     PHP never hears about (FPM's request_terminate_timeout, SIGKILL) is
     *     caught on the retry, by SavedManifests::startFrom().
     *   - Composer keeps the package lists it downloaded in COMPOSER_HOME, so the
     *     next attempt gets further.
     *
     * @param list<string> $args
     * @return array{code:int, output:string}
     */
    protected function runInProcess(array $args): array
    {
        $path = $this->workDir.'/resolve.attempt.json';
        $attempts = $this->giveUpOrAnnounce($path);
        $started = microtime(true);
        @file_put_contents($path, json_encode(['attempts' => $attempts + 1, 'announced' => false, 'startedAt' => $started]));

        $done = false;
        $workDir = $this->workDir;
        $installPath = $this->installPath;

        register_shutdown_function(static function () use (&$done, $path, $started, $workDir, $installPath): void {
            // @phpstan-ignore if.alwaysFalse ($done is set by reference once the work completes)
            if ($done) {
                return;
            }

            // First: anything that fails below would replace it.
            $error = error_get_last();

            SavedManifests::putBack($workDir, $installPath);

            $message = (string) ($error['message'] ?? '');
            $record = (array) json_decode((string) @file_get_contents($path), true);
            $record['stopped'] = match (true) {
                str_contains($message, 'Maximum execution time') => 'time',
                str_contains($message, 'Allowed memory size') => 'memory',
                default => 'unknown',
            };
            $record['seconds'] = (int) round(microtime(true) - $started);
            $record['timeLimit'] = (int) ini_get('max_execution_time');
            $record['memoryLimit'] = (string) ini_get('memory_limit');
            @file_put_contents($path, json_encode($record));
        });

        try {
            return $this->composer->run($args);
        } finally {
            $done = true;
            @unlink($path);
        }
    }

    /** @return int how many attempts were killed before this one */
    protected function giveUpOrAnnounce(string $path): int
    {
        $previous = is_file($path) ? (array) json_decode((string) @file_get_contents($path), true) : [];
        $attempts = (int) ($previous['attempts'] ?? 0);

        if ($attempts <= 0) {
            return 0;
        }

        $how = $this->howItStopped($previous);

        if ($attempts >= self::ATTEMPTS) {
            @unlink($path);
            SavedManifests::startFrom($this->translator, $this->workDir, $this->installPath);

            throw new RuntimeException(
                $this->translator->trans('flarum-extension-manager.api.composer.resolve_gave_up', ['how' => $how, 'attempts' => self::ATTEMPTS]).' '.$this->limitAdvice($previous)
            );
        }

        if (empty($previous['announced'])) {
            $previous['announced'] = true;
            @file_put_contents($path, json_encode($previous));

            throw new NotYet(
                $this->translator->trans('flarum-extension-manager.api.composer.resolve_retrying', ['how' => $how, 'attempt' => $attempts + 1, 'attempts' => self::ATTEMPTS])
            );
        }

        return $attempts;
    }

    /** @param array<string,mixed> $attempt */
    protected function howItStopped(array $attempt): string
    {
        $seconds = (int) ($attempt['seconds'] ?? 0);

        return match ($attempt['stopped'] ?? null) {
            'time' => $this->translator->trans('flarum-extension-manager.api.composer.stopped_time', ['seconds' => (int) ($attempt['timeLimit'] ?? $seconds)]),
            'memory' => $this->translator->trans('flarum-extension-manager.api.composer.stopped_memory', ['limit' => (string) ($attempt['memoryLimit'] ?? '?')]),
            'unknown' => $this->translator->trans('flarum-extension-manager.api.composer.stopped_unknown', ['seconds' => $seconds]),
            default => $this->translator->trans('flarum-extension-manager.api.composer.stopped'),
        };
    }

    /** @param array<string,mixed> $attempt */
    protected function limitAdvice(array $attempt): string
    {
        return match ($attempt['stopped'] ?? null) {
            'memory' => $this->translator->trans('flarum-extension-manager.api.composer.advice_memory'),
            default => $this->translator->trans('flarum-extension-manager.api.composer.advice_time'),
        };
    }

    /** @return array<string,mixed> */
    protected function readJson(string $path): array
    {
        return (array) json_decode((string) file_get_contents($path), true);
    }
}
