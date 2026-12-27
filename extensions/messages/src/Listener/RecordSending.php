<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Listener;

use Flarum\Messages\Dialog\Event\MembersAdded;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessage\Event\Created;
use Flarum\Messages\RecipientGroups;
use Flarum\Messages\SendingRecord;

class RecordSending
{
    public function __construct(
        protected SendingRecord $record,
        protected RecipientGroups $recipientGroups
    ) {
    }

    public function whenMessageCreated(Created $event): void
    {
        $message = $event->message;

        if (! $message->user_id || in_array($message->type, DialogMessage::MEMBERSHIP_NOTICES, true)) {
            return;
        }

        $this->record->recordMessage($message->user_id);

        if ($message->number === 1) {
            $this->record->recordNewDialog($message->user_id);
            $this->record->recordReached($message->user_id, (int) $message->dialog?->recipient_count);
        }
    }

    public function whenMembersAdded(MembersAdded $event): void
    {
        $this->record->recordReached(
            $event->actor->id,
            count($event->userIds) + $this->recipientGroups->countMembers($event->groupIds, $event->actor)
        );
    }
}
