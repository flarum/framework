<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager;

use Flarum\Audit\AuditLogger;
use Flarum\ExtensionManager\Event\CopiesPruned;
use Flarum\ExtensionManager\Event\CredentialRemoved;
use Flarum\ExtensionManager\Event\CredentialSaved;
use Flarum\ExtensionManager\Event\PhpPathChanged;
use Flarum\ExtensionManager\Event\RepositoryAdded;
use Flarum\ExtensionManager\Event\RepositoryRemoved;
use Flarum\ExtensionManager\Event\RetentionChanged;
use Flarum\ExtensionManager\Event\RunEvent;
use Flarum\ExtensionManager\Event\RunFailed;
use Flarum\ExtensionManager\Event\RunFinished;
use Flarum\ExtensionManager\Event\RunRolledBack;
use Flarum\ExtensionManager\Event\RunStarted;
use Flarum\ExtensionManager\Event\RunStopped;
use Flarum\ExtensionManager\Event\StabilityChanged;
use Flarum\ExtensionManager\Plan\Change;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/** Records what was done here in flarum/audit. Never a credential, nor an error's text, which can quote one. */
class AuditIntegration
{
    /** @var string[] */
    public static array $actions = [
        'extension_manager.run_started',
        'extension_manager.run_finished',
        'extension_manager.run_failed',
        'extension_manager.run_stopped',
        'extension_manager.run_rolled_back',
        'extension_manager.repository_added',
        'extension_manager.repository_removed',
        'extension_manager.stability_changed',
        'extension_manager.credential_saved',
        'extension_manager.credential_removed',
        'extension_manager.php_path_changed',
        'extension_manager.retention_changed',
        'extension_manager.copies_pruned',
    ];

    public function __invoke(Container $container): void
    {
        $events = $container->make(Dispatcher::class);

        $events->listen(RunStarted::class, fn (RunStarted $e) => $this->logRun('run_started', $e));
        $events->listen(RunFinished::class, fn (RunFinished $e) => $this->logRun('run_finished', $e, [
            'changed' => count($e->changes),
            'changes' => array_map(fn (Change $change): array => $change->toArray(), $e->changes),
        ]));
        $events->listen(RunFailed::class, fn (RunFailed $e) => $this->logRun('run_failed', $e, ['step' => (string) $e->run->errorStep]));
        $events->listen(RunStopped::class, fn (RunStopped $e) => $this->logRun('run_stopped', $e));
        $events->listen(RunRolledBack::class, fn (RunRolledBack $e) => $this->logRun(
            'run_rolled_back',
            $e,
            ['automatic' => $e->automatic] + ($e->automatic ? ['step' => (string) $e->run->errorStep] : [])
        ));

        $events->listen(RepositoryAdded::class, fn (RepositoryAdded $e) => $this->log('repository_added', ['type' => $e->type] + $this->source($e->url)));
        $events->listen(RepositoryRemoved::class, fn (RepositoryRemoved $e) => $this->log('repository_removed', $this->source($e->url)));
        $events->listen(StabilityChanged::class, fn (StabilityChanged $e) => $this->log('stability_changed', [
            'minimum_stability' => $e->minimumStability,
            'prefer_stable' => $e->preferStable,
        ]));
        $events->listen(CredentialSaved::class, fn (CredentialSaved $e) => $this->log('credential_saved', ['kind' => $e->kind, 'host' => $e->host]));
        $events->listen(CredentialRemoved::class, fn (CredentialRemoved $e) => $this->log('credential_removed', ['kind' => $e->kind, 'host' => $e->host]));
        $events->listen(PhpPathChanged::class, fn (PhpPathChanged $e) => $this->log('php_path_changed', ['path' => (string) $e->path, 'automatic' => $e->path === null]));
        $events->listen(RetentionChanged::class, fn (RetentionChanged $e) => $this->log('retention_changed', [
            'keep_days' => $e->keepDays,
            'keep_runs' => $e->keepRuns,
        ]));
        $events->listen(CopiesPruned::class, fn (CopiesPruned $e) => $this->log('copies_pruned', ['removed' => $e->removed, 'freed' => $e->freed]));
    }

    /** @param array<string,mixed> $payload */
    protected function log(string $action, array $payload): void
    {
        AuditLogger::log('extension_manager.'.$action, $payload);
    }

    /**
     * Not the URL: moderators can be let into the log, and a private repository's can
     * have its key anywhere in it.
     *
     * @return array{host:string, local:bool}
     */
    protected function source(string $url): array
    {
        $host = parse_url($url, PHP_URL_HOST);

        // git@github.com:acme/one.git, which some write with ssh:// in front.
        if (! is_string($host)) {
            $host = preg_match('#^(?:ssh://)?[^/]+@([a-z0-9._-]+):#i', $url, $m) ? $m[1] : '';
        }

        return ['host' => $host, 'local' => $host === '' && ! str_contains($url, '://')];
    }

    /**
     * Another person's request can be the one announcing a run (see RunAnnouncer),
     * and Audit takes the actor, client and address from the request: theirs would
     * be recorded as the admin's.
     *
     * @param array<string,mixed> $outcome
     */
    protected function logRun(string $action, RunEvent $event, array $outcome = []): void
    {
        $request = [AuditLogger::$actor, AuditLogger::$client, AuditLogger::$ipAddress, AuditLogger::$path];

        // A start is announced where it was asked for. Nothing else is, even in a request by the same person.
        if (! $event instanceof RunStarted || AuditLogger::$actor?->id !== $event->actor?->id) {
            [AuditLogger::$actor, AuditLogger::$client, AuditLogger::$ipAddress, AuditLogger::$path] = [$event->actor, $event->fromConsole ? 'cli' : 'unknown', null, null];
        }

        try {
            // The entry's own time is when it was announced.
            $ended = $event instanceof RunStarted ? [] : ['ended_at' => gmdate(DATE_ATOM, $event->run->movedAt)];

            $this->log($action, [
                'run' => $event->run->id,
                'mode' => $event->mode,
                // The browser's sentence can use plain values only.
                'package' => $event->packages[0] ?? '',
                'others' => max(0, count($event->packages) - 1),
                'packages' => $event->packages,
            ] + $outcome + $ended);
        } finally {
            [AuditLogger::$actor, AuditLogger::$client, AuditLogger::$ipAddress, AuditLogger::$path] = $request;
        }
    }
}
