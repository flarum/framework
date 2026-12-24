<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Data;

use Flarum\Gdpr\Data\Type;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageFlag;
use Flarum\Messages\UserDialogState;
use Illuminate\Support\Arr;

/**
 * A member's private messages, for flarum/gdpr. Follows what it does with
 * posts: all of them in the export, addresses removed on anonymising, gone on
 * erasure. Erasure goes through the model so the dialogs' first and last
 * message pointers are repaired as each message leaves, and copies of them
 * that reports to moderators hold are removed.
 */
class Messages extends Type
{
    public static function piiFields(): array
    {
        return ['ip_address'];
    }

    public function export(): ?array
    {
        $export = [];

        DialogMessage::query()
            ->where('user_id', $this->user->id)
            ->orderBy('created_at')
            ->each(function (DialogMessage $message) use (&$export) {
                $export[] = [
                    "messages/message-{$message->id}.json" => $this->encodeForExport(
                        Arr::only($message->toArray(), ['content', 'created_at', 'ip_address', 'dialog_id'])
                    ),
                ];
            });

        return $export ?: null;
    }

    public function anonymize(): void
    {
        DialogMessage::query()
            ->where('user_id', $this->user->id)
            ->update(['ip_address' => null]);

        // Anonymising resets preferences, which would share receipts they had opted out of.
        UserDialogState::query()
            ->where('user_id', $this->user->id)
            ->update(['last_read_message_id' => 0, 'last_read_at' => null]);

        // A NOT NULL column, which GDPR's own user anonymising leaves alone.
        $this->user->newQuery()->whereKey($this->user->id)->update(['marked_all_dialogs_read_id' => 0]);
        $this->user->setAttribute('marked_all_dialogs_read_id', 0)->syncOriginalAttribute('marked_all_dialogs_read_id');
    }

    public function delete(): void
    {
        $messages = DialogMessage::query()->where('user_id', $this->user->id);

        // Reports go with the messages they are of.
        if (DialogMessageFlag::stored()) {
            Dialog::deleteDesertedAfter(
                $this->user,
                DialogMessageFlag::query()->whereIn('dialog_message_id', (clone $messages)->select('id'))
            );
        }

        // In one statement up front, rather than one per message below.
        DialogMessage::deleteNotificationsAbout((clone $messages)->select('id')->toBase());

        // One at a time, so each repairs its conversation's pointers.
        DialogMessage::withoutDeletingNotifications(function () use ($messages) {
            // By ID: paging by offset skips rows as those before them are deleted.
            foreach ($messages->lazyById() as $message) {
                $message->delete();
            }
        });

        $this->deleteFromReports();
    }

    /**
     * Reports of their own messages went with them. Reports of others' messages
     * may hold copies of theirs, as context. Every report is read: the member's
     * messages in a conversation may have been deleted forever already, while
     * copies of them remain. Only open reports are kept, so there are few.
     */
    protected function deleteFromReports(): void
    {
        if (! DialogMessageFlag::stored()) {
            return;
        }

        DialogMessageFlag::query()->select(['id', 'snapshot'])->lazyById()->each(function (DialogMessageFlag $flag) {
            if (! $this->holdsCopies($flag)) {
                return;
            }

            // Locked, so that two erasures at once can't put back what the other removed.
            $flag->getConnection()->transaction(function () use ($flag) {
                $flag = DialogMessageFlag::query()->lockForUpdate()->find($flag->id);

                if ($flag && $this->holdsCopies($flag)) {
                    $flag->snapshot = ['messages' => array_values(array_filter(
                        $flag->snapshot['messages'] ?? [],
                        fn (array $message) => ($message['userId'] ?? null) !== $this->user->id
                    ))];
                    $flag->save();
                }
            });
        });
    }

    protected function holdsCopies(DialogMessageFlag $flag): bool
    {
        return in_array($this->user->id, array_column($flag->snapshot['messages'] ?? [], 'userId'), true);
    }
}
