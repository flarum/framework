<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Api;

use Flarum\Api\Context;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Database\Eloquent\Collection;
use Flarum\Extension\ExtensionManager;
use Flarum\Messages\DialogMessage;
use Flarum\Notification\Notification;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Notifications about messages, with flarum/likes enabled, include the message.
 * Whether it may be liked reads its conversation's members and their groups,
 * and rendering it looks up whom it mentions. Loaded for every message at
 * once, rather than one by one.
 *
 * A relation loaded here is serialised as it is when included, so each is
 * scoped to what the actor may see. Except the users' groups (UserResource
 * leaves out the hidden ones), and `directMembers`, which is never serialised
 * and has to hold every member for the permission checks.
 *
 * Not through eagerLoadWhere('subject'), which would replace core's own
 * loading of the other subjects' relations.
 */
class LoadLikedMessageSubjects
{
    public function __construct(
        protected ExtensionManager $extensions
    ) {
    }

    public function __invoke(Context $context, mixed $data): void
    {
        $messages = [];

        // A page of notifications from Index, a single one from Show.
        foreach (is_array($data) ? $data['models'] : [$data] as $notification) {
            if ($notification instanceof Notification && $notification->subject instanceof DialogMessage) {
                $messages[] = $notification->subject;
            }
        }

        if ($messages === []) {
            return;
        }

        $relations = [
            'dialog' => $this->scopedBy('dialogs', $context),
            'dialog.users' => $this->scopedBy('users', $context),
            'dialog.users.groups',
            'dialog.directMembers.groups',
        ];

        if ($this->extensions->isEnabled('flarum-mentions')) {
            $relations['mentionsUsers'] = $this->scopedBy('users', $context);
            $relations['mentionsGroups'] = $this->scopedBy('groups', $context);
            $relations['mentionsPosts'] = $this->scopedBy('posts', $context);
            $relations['mentionsPosts.user'] = $this->scopedBy('users', $context);
            $relations['mentionsPosts.discussion'] = $this->scopedBy('discussions', $context);

            if ($this->extensions->isEnabled('flarum-tags')) {
                $relations['mentionsTags'] = $this->scopedBy('tags', $context);
            }
        }

        (new Collection($messages))->loadMissing($relations);
    }

    protected function scopedBy(string $type, Context $context): callable
    {
        $resource = $context->resource($type);

        return function (Relation $query) use ($resource, $context): void {
            if ($resource instanceof AbstractDatabaseResource) {
                $resource->scope($query->getQuery(), $context);
            }
        };
    }
}
