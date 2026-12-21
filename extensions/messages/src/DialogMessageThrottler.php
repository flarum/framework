<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Carbon\Carbon;
use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Rate limits sending, the way core's PostCreationThrottler limits posting.
 * A pause between messages (and before renaming or adding to a group), and
 * caps on how many conversations one member can open in an hour and how many
 * people they reach, by opening them and by bringing people into groups. The caps are what stop a fresh account working through the member
 * list, each message going out as an email from the forum's own address.
 */
class DialogMessageThrottler
{
    /** Seconds between one member's messages. */
    public static int $timeout = 10;

    /** New conversations one member may open in an hour. */
    public static int $newDialogsPerHour = 10;

    /**
     * People one member may reach in an hour through conversations they open
     * and people and Groups they bring into groups. Never fewer than one message may go
     * to (RecipientLimit), so the largest group the forum allows can be
     * started.
     */
    public static int $newRecipientsPerHour = 20;

    public function __construct(
        protected RecipientLimit $recipientLimit
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        // Not Arr::get(): a key with dots in it would win over what the request
        // goes on to use.
        $data = ((array) $request->getParsedBody())['data'] ?? [];
        $attributes = (array) ($data['attributes'] ?? []);
        $dialogId = $data['relationships']['dialog']['data']['id'] ?? null;
        $route = $request->getAttribute('routeName');

        // Naming a group posts a notice everyone in it sees, so it waits as a
        // message does. Not marking it read, through the same endpoint.
        $renaming = $route === 'dialogs.update' && array_key_exists('name', $attributes);
        // Bringing people into a group reaches them as opening one would.
        $adding = $route === 'dialogs.addMembers';

        if ($route !== 'dialog-messages.create' && ! $renaming && ! $adding) {
            return null;
        }

        $actor = RequestUtil::getActor($request);

        if ($actor->can('dialog.sendMessageWithoutThrottle')) {
            return false;
        }

        // Who comes and goes is no message of theirs to pause after.
        if (DialogMessage::where('user_id', $actor->id)
            ->whereNotIn('type', DialogMessage::MEMBERSHIP_NOTICES)
            ->where('created_at', '>=', Carbon::now()->subSeconds(self::$timeout))
            ->exists()) {
            return true;
        }

        if ($renaming) {
            return null;
        }

        if ($adding) {
            $reaching = count(array_filter((array) ($attributes['users'] ?? []), fn ($user) => is_array($user)))
                + $this->membersOf(NewRecipients::ids($attributes['groups'] ?? []) ?? [], $actor);

            return $reaching && $this->reachedThisHour($actor) + $reaching > max(self::$newRecipientsPerHour, $this->recipientLimit->get()) ? true : null;
        }

        // A message with no dialog opens one, unless the pair already talk
        // directly. A group always opens one.
        $reaching = $dialogId ? 0 : $this->recipientsOfNewDialog($actor->id, $attributes);

        if ($reaching || (! $dialogId && ! empty($attributes['groups']))) {
            // Conversations they opened themselves, by their first messages:
            // being added to others' doesn't use up a member's allowance.
            $opened = DialogMessage::query()
                ->where('user_id', $actor->id)
                ->where('number', 1)
                ->where('created_at', '>=', Carbon::now()->subHour())
                ->pluck('dialog_id');

            if ($opened->count() >= self::$newDialogsPerHour) {
                return true;
            }

            $reached = $this->reachedThisHour($actor, $opened->all());

            // A message to more than the limit is refused anyway, saying so,
            // rather than throttled.
            $limit = $this->recipientLimit->get();

            if ($reached + (! empty($attributes['groups']) ? $reaching : min($reaching, $limit)) > max(self::$newRecipientsPerHour, $limit)) {
                return true;
            }
        }

        return null;
    }

    /**
     * How many people the member has reached in the last hour: through the
     * conversations they opened, and those they brought into groups.
     *
     * @param int[]|null $opened The conversations they opened, if known.
     */
    private function reachedThisHour(User $actor, ?array $opened = null): int
    {
        $actorId = $actor->id;
        $since = Carbon::now()->subHour();

        $opened ??= DialogMessage::query()
            ->where('user_id', $actorId)
            ->where('number', 1)
            ->where('created_at', '>=', $since)
            ->pluck('dialog_id')
            ->all();

        $recorded = Dialog::query()->whereIn('id', $opened);
        $reached = (int) (clone $recorded)->sum('recipient_count');
        // Older conversations predate the stored reach count.
        $reached += UserDialogState::query()
            ->whereIn('dialog_id', $recorded->whereNull('recipient_count')->select('id'))
            ->where('user_id', '!=', $actorId)->count();

        // Each notice lists those it brought in: people, and Groups, which
        // reach their members.
        $groups = [];

        DialogMessage::query()
            ->where('user_id', $actorId)
            ->whereIn('type', [DialogMessage::USERS_ADDED, DialogMessage::GROUPS_ADDED])
            ->where('created_at', '>=', $since)
            ->each(function (DialogMessage $notice) use (&$reached, &$groups) {
                $reached += count((array) ($notice->eventData()['users'] ?? []));
                $groups = [...$groups, ...(array) ($notice->eventData()['groups'] ?? [])];
            });

        return $reached + $this->membersOf(array_map('intval', $groups), $actor);
    }

    /**
     * How many people a message with no dialog would open one with: none when
     * it continues the pair's direct conversation.
     */
    private function recipientsOfNewDialog(int $actorId, array $attributes): int
    {
        $recipients = array_unique(array_map('intval', array_filter(
            Arr::pluck($attributes['users'] ?? [], 'id'),
            fn (mixed $id) => $id && (int) $id !== $actorId
        )));

        $groups = array_values(array_unique(array_filter(
            Arr::pluck($attributes['groups'] ?? [], 'id'),
            fn (mixed $id) => is_int($id) || is_string($id)
        )));
        if ($groups && count($groups) <= RecipientGroups::LIMIT) {
            $actor = User::find($actorId);
            $allowed = resolve(RecipientGroups::class)->ids();
            if ($actor && $actor->hasPermission(RecipientGroups::PERMISSION) && ! array_diff($groups, $allowed)) {
                return User::query()->where('users.id', '!=', $actorId)
                    ->where(function ($query) use ($recipients, $groups) {
                        $query->whereIn('users.id', $recipients)->orWhereHas('groups', fn ($query) => $query->whereIn('groups.id', $groups));
                    })->count();
            }
        }

        // A group is always new.
        if (count($recipients) !== 1) {
            return count($recipients);
        }

        $continues = Dialog::query()
            ->where('type', Dialog::DIRECT)
            ->whereRelation('users', 'user_id', $actorId)
            ->whereRelation('users', 'user_id', reset($recipients))
            ->exists();

        return $continues ? 0 : 1;
    }

    /**
     * How many members the Groups have, besides the actor, counting only those
     * the actor may address: others are refused anyway, and their size isn't
     * the actor's to learn from being throttled or not.
     *
     * @param int[] $groupIds
     */
    private function membersOf(array $groupIds, User $actor): int
    {
        $groupIds = array_intersect(array_unique($groupIds), resolve(RecipientGroups::class)->ids());

        if (! $groupIds || ! $actor->hasPermission(RecipientGroups::PERMISSION)) {
            return 0;
        }

        return (int) UserDialogState::query()->getConnection()->table('group_user')
            ->whereIn('group_id', $groupIds)
            ->where('user_id', '!=', $actor->id)
            ->distinct()
            ->count('user_id');
    }
}
