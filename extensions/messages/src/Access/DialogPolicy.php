<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Access;

use Closure;
use Flarum\Messages\Dialog;
use Flarum\Messages\GroupNames;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;

class DialogPolicy extends AbstractPolicy
{
    /** @var array{User, Dialog}|null */
    protected static ?array $visible = null;

    public function __construct(
        protected GroupNames $names
    ) {
    }

    /**
     * Ask the policies about a dialog already found among those the actor can
     * see, without the query that checks it: listing dialogs would otherwise
     * run one for each. Only for as long as the callback runs, as the actor
     * may leave or be taken out.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public static function whileVisible(User $actor, Dialog $dialog, Closure $callback): mixed
    {
        $previous = static::$visible;
        static::$visible = [$actor, $dialog];

        try {
            return $callback();
        } finally {
            static::$visible = $previous;
        }
    }

    public function view(User $actor, Dialog $dialog): bool
    {
        if (static::$visible === [$actor, $dialog]) {
            return true;
        }

        return Dialog::whereVisibleTo($actor)->where('id', $dialog->id)->exists();
    }

    /**
     * Only a group: leaving a direct conversation would leave nobody in it.
     */
    public function leave(User $actor, Dialog $dialog): bool
    {
        return $dialog->isGroup() && $this->view($actor, $dialog);
    }

    public function rename(User $actor, Dialog $dialog): bool
    {
        return $this->names->canRename($actor, $dialog) && $this->view($actor, $dialog);
    }

    public function addMembers(User $actor, Dialog $dialog): bool
    {
        return MessagingPermission::canAddMembersTo($actor, $dialog) && $this->view($actor, $dialog);
    }

    public function removeMembers(User $actor, Dialog $dialog): bool
    {
        return MessagingPermission::canRemoveMembersFrom($actor, $dialog) && $this->view($actor, $dialog);
    }

    public function sendMessage(User $actor, Dialog $dialog): bool
    {
        return $this->view($actor, $dialog) && MessagingPermission::canSendIn($actor, $dialog);
    }
}
