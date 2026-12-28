<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Host\CompiledCode;
use Flarum\ExtensionManager\Host\ErrorLog;
use Flarum\ExtensionManager\Host\SiteHealth;
use Flarum\ExtensionManager\Host\Verdict;
use Flarum\ExtensionManager\Plan\CoreOverrides;
use Flarum\ExtensionManager\Run\NotYet;
use Flarum\ExtensionManager\Run\Run;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\ClientInterface;

/**
 * Whether the site answers before the update and still does after it.
 *
 * Asked before, because a site that was already down, or a host the check can't
 * run on, would fail afterwards too, and the update would be undone for a fault
 * that isn't its own.
 */
class SiteCheck
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected ClientInterface $http,
        protected CompiledCode $code,
        protected string $installPath,
        protected string $vendorPath,
        protected string $workDir,
        protected string $storagePath,
        protected string $siteUrl,
    ) {
    }

    public function before(): string
    {
        $health = SiteHealth::at($this->translator, $this->http, $this->siteUrl);

        if ($health === null) {
            $this->remember('unchecked');

            return $this->translator->trans('flarum-extension-manager.api.composer.health_no_address');
        }

        $result = $health->check(2);
        $this->remember($result['ok'] ? 'ok' : 'down');

        return $result['ok']
            ? $this->translator->trans('flarum-extension-manager.api.composer.health_ok_before')
            : $this->translator->trans('flarum-extension-manager.api.composer.health_down_before', ['why' => $result['why']]);
    }

    /**
     * Only once the web server serves the new files: before that this would ask
     * whether the OLD code still works.
     *
     * @return array{note:string, broken:bool} the note says what is wrong when this update broke the site
     */
    public function after(Run $run): array
    {
        $health = SiteHealth::at($this->translator, $this->http, $this->siteUrl);
        $before = $this->remembered();

        if ($health === null || $before === 'unchecked') {
            return $this->fine('health_not_checked');
        }

        $result = $health->check(3);

        // Flarum's "Update Flarum" page, from a web server that still runs the old
        // code against the migrated database: not a broken update.
        if (! $result['ok'] && ($result['status'] ?? null) === 503 && $this->code->maybeStillOld()) {
            throw new NotYet($this->translator->trans('flarum-extension-manager.api.composer.health_503_waiting'));
        }

        return match (Verdict::from($before, $result['ok'])) {
            Verdict::HEALTHY => $this->fine('health_ok_after'),
            Verdict::ALREADY_BROKEN => $this->fine('health_still_down'),
            Verdict::NOT_JUDGED => $this->fine('health_not_checked'),
            default => ['note' => $this->explain($result['why'], $run), 'broken' => true],
        };
    }

    /** @return array{note:string, broken:bool} */
    protected function fine(string $key): array
    {
        return ['note' => $this->translator->trans('flarum-extension-manager.api.composer.'.$key), 'broken' => false];
    }

    protected function explain(string $why, Run $run): string
    {
        $logged = $this->storagePath === ''
            ? null
            : (new ErrorLog($this->storagePath))->latest(max(1, $run->startedAt));

        $said = $logged === null
            ? $why
            : $why.' '.$this->translator->trans('flarum-extension-manager.api.composer.the_error_was', ['error' => $logged]);

        // An error in one of Flarum's classes reads as if Flarum were broken, when
        // an extension ships its own, older copy of that class.
        $culprit = CoreOverrides::culpritFor($logged.' '.$why, $this->coreOverrides());

        return $culprit === null
            ? $said
            : $said.' '.$this->translator->trans('flarum-extension-manager.api.composer.replaced_core_class', $culprit);
    }

    /** @return list<array{package:string, classes:list<string>}> */
    protected function coreOverrides(): array
    {
        $lock = json_decode((string) @file_get_contents($this->installPath.'/composer.lock'), true);

        return (new CoreOverrides())->find(array_values((array) ($lock['packages'] ?? [])), $this->vendorPath);
    }

    /** On disk: the process that asks before is often not the one that asks after. */
    protected function remember(string $state): void
    {
        @file_put_contents($this->workDir.'/health.before', $state);
    }

    protected function remembered(): string
    {
        $saved = @file_get_contents($this->workDir.'/health.before');

        return is_string($saved) && $saved !== '' ? trim($saved) : 'unchecked';
    }
}
