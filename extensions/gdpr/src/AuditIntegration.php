<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr;

use Flarum\Audit\AuditLogger;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Events\ErasureCancelled;
use Flarum\Gdpr\Events\ErasureConfirmed;
use Flarum\Gdpr\Events\ErasureRequested;
use Flarum\Gdpr\Events\Exported;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Audit log integration for flarum/gdpr.
 *
 * Records the two privacy-sensitive operations — erasure (deletion/anonymization) and export —
 * in the audit log. Wired into flarum/audit through the Flarum\Audit\Extend\Audit extender's
 * `using()` escape hatch, behind an Extend\Conditional so it's only active when flarum-audit is
 * installed.
 *
 * Both operations run in queued jobs, where the request-scoped AuditLogger::$actor is not set.
 * We therefore set the actor explicitly before logging (the same pattern core integrations use,
 * e.g. CoreUserIntegration::loggedIn): the erasure is attributed to whoever processed it
 * (ErasureRequest::processed_by — null when the scheduled task applied the default action, or when
 * that person's account is gone), and the export to the actor who requested it.
 */
class AuditIntegration
{
    /**
     * @var string[]
     */
    public static array $actions = [
        'user.gdpr_erasure_requested',
        'user.gdpr_erasure_confirmed',
        'user.gdpr_erasure_cancelled',
        'user.gdpr_anonymized',
        'user.gdpr_deleted',
        'user.gdpr_exported',
    ];

    public function __invoke(Container $container): void
    {
        $events = $container->make(Dispatcher::class);

        $events->listen(ErasureRequested::class, [$this, 'erasureRequested']);
        $events->listen(ErasureConfirmed::class, [$this, 'erasureConfirmed']);
        $events->listen(ErasureCancelled::class, [$this, 'erasureCancelled']);
        $events->listen(Erasing::class, [$this, 'erasing']);
        $events->listen(Erased::class, [$this, 'erased']);
        $events->listen(Exported::class, [$this, 'exported']);
    }

    public function erasureRequested(ErasureRequested $event): void
    {
        AuditLogger::$actor = $event->actor;

        AuditLogger::log('user.gdpr_erasure_requested', [
            'user_id' => $event->request->user_id,
        ]);
    }

    public function erasureConfirmed(ErasureConfirmed $event): void
    {
        AuditLogger::$actor = $event->actor;

        AuditLogger::log('user.gdpr_erasure_confirmed', [
            'user_id' => $event->request->user_id,
        ]);
    }

    public function erasureCancelled(ErasureCancelled $event): void
    {
        AuditLogger::$actor = $event->actor;

        AuditLogger::log('user.gdpr_erasure_cancelled', [
            'user_id' => $event->request->user_id,
        ]);
    }

    /**
     * For what the deletion events log, whether or not Erased reaches this class.
     */
    public function erasing(Erasing $event): void
    {
        AuditLogger::$actor = $event->user->processedBy;
    }

    public function erased(Erased $event): void
    {
        // Map the erasure mode to a distinct action string.
        $action = $event->mode === ErasureRequest::MODE_ANONYMIZATION
            ? 'user.gdpr_anonymized'
            : 'user.gdpr_deleted';

        $processedBy = $event->request?->processed_by;

        // Attribute the log entry to the processor. A null processor (system erasure) leaves the
        // actor null, which the audit log renders as a system/guest action.
        // Someone who deleted their own account can no longer be looked up.
        AuditLogger::$actor = match (true) {
            ! $processedBy => null,
            (int) $processedBy === $event->user->id => $event->user,
            default => User::find($processedBy),
        };

        AuditLogger::log($action, [
            'user_id' => $event->user->id,
            'processed_by' => $processedBy,
        ]);
    }

    public function exported(Exported $event): void
    {
        AuditLogger::$actor = $event->actor;

        AuditLogger::log('user.gdpr_exported', [
            'user_id' => $event->user->id,
        ]);
    }
}
