<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Flarum\Audit\AuditLogger;
use Flarum\Group\Group;
use Flarum\Messages\Dialog\Event\MembersAdded;
use Flarum\Messages\Dialog\Event\MembersRemoved;
use Flarum\Messages\DialogMessage\Event\Created;
use Flarum\Messages\DialogMessage\Event\Deleted;
use Flarum\Messages\DialogMessage\Event\Hidden;
use Flarum\Messages\DialogMessage\Event\Restored;
use Flarum\Messages\DialogMessage\Event\Revised;
use Flarum\Messages\DialogMessageFlag\Event\Created as FlagCreated;
use Flarum\Messages\DialogMessageFlag\Event\Dismissed as FlagsDismissed;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Who wrote to whom in private conversations, for flarum/audit. Never what was
 * written.
 */
class AuditIntegration
{
    public static array $actions = [
        'dialog.started',
        'dialog.posted',
        'dialog.group_started',
        'dialog.group_posted',
        'dialog.message_edited',
        'dialog.message_hidden',
        'dialog.message_restored',
        'dialog.message_deleted',
        'dialog.member_added',
        'dialog.member_removed',
        'dialog.group_added',
        'dialog.group_removed',
        'dialog.message_flagged',
        'dialog.message_flags_dismissed',
    ];

    public function __invoke(Container $container): void
    {
        $events = $container->make(Dispatcher::class);

        $events->listen(Created::class, [$this, 'messageCreated']);

        // What was done to a message, and whose it was: never what it said.
        $events->listen(Revised::class, fn (Revised $event) => $this->messageChanged('dialog.message_edited', $event->message));
        $events->listen(Hidden::class, fn (Hidden $event) => $this->messageChanged('dialog.message_hidden', $event->message));
        $events->listen(Restored::class, fn (Restored $event) => $this->messageChanged('dialog.message_restored', $event->message));
        $events->listen(Deleted::class, fn (Deleted $event) => $this->messageChanged('dialog.message_deleted', $event->message, $event->dialogId));

        $events->listen(FlagCreated::class, fn (FlagCreated $event) => AuditLogger::log('dialog.message_flagged', [
            'dialog_id' => $event->dialogId,
            'message_id' => $event->messageId,
            'user_id' => $event->authorId,
        ]));
        $events->listen(FlagsDismissed::class, fn (FlagsDismissed $event) => AuditLogger::log('dialog.message_flags_dismissed', [
            'dialog_id' => $event->dialogId,
            'message_id' => $event->messageId,
            'user_id' => $event->authorId,
        ]));

        $events->listen(MembersAdded::class, fn (MembersAdded $event) => $this->membersChanged('added', $event->dialog, $event->userIds, $event->groupIds));
        $events->listen(MembersRemoved::class, fn (MembersRemoved $event) => $this->membersChanged('removed', $event->dialog, $event->userIds, $event->groupIds));
    }

    public function messageCreated(Created $event): void
    {
        $message = $event->message;
        $dialog = $message->dialog;

        // What members wrote to whom, not the conversation's own notices.
        if (! $dialog || ! $message->isComment()) {
            return;
        }

        // Numbers are refreshed from the database before the event, and a
        // conversation's first message is always number 1.
        $action = (int) $message->number === 1 ? 'dialog.started' : 'dialog.posted';

        // One entry per recipient: audit shows and searches a single user per
        // entry, and conversations will not always be between two people.
        $dialog->users()
            ->where('users.id', '!=', $message->user_id)
            ->each(fn (User $recipient) => AuditLogger::log($action, [
                'dialog_id' => $dialog->id,
                'user_id' => $recipient->id,
            ]));

        $groupAction = (int) $message->number === 1 ? 'dialog.group_started' : 'dialog.group_posted';
        $dialog->groups()->each(fn (Group $group) => AuditLogger::log($groupAction, [
            'dialog_id' => $dialog->id,
            'group_id' => $group->id,
        ]));
    }

    /**
     * @param int[] $userIds
     * @param int[] $groupIds
     */
    public function membersChanged(string $change, Dialog $dialog, array $userIds, array $groupIds): void
    {
        foreach ($userIds as $userId) {
            AuditLogger::log("dialog.member_$change", ['dialog_id' => $dialog->id, 'user_id' => $userId]);
        }

        foreach ($groupIds as $groupId) {
            AuditLogger::log("dialog.group_$change", ['dialog_id' => $dialog->id, 'group_id' => $groupId]);
        }
    }

    public function messageChanged(string $action, DialogMessage $message, ?int $dialogId = null): void
    {
        AuditLogger::log($action, [
            'dialog_id' => $dialogId ?? $message->dialog_id,
            'message_id' => $message->id,
            'user_id' => $message->user_id,
        ]);
    }
}
