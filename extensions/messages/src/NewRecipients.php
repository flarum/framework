<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Flarum\Foundation\ValidationException;
use Flarum\Locale\Translator;
use Flarum\Messages\Access\MessagingPermission;
use Flarum\User\User;

/**
 * Who may be brought into a conversation: the recipients of a new one, and
 * those added to a group later.
 */
class NewRecipients
{
    /** The preference by which a member turns away new conversations. */
    public const REFUSE_PREFERENCE = 'refuseNewMessages';

    public function __construct(
        protected Translator $translator,
        protected RecipientGroups $groups,
    ) {
    }

    /**
     * Whether the member turns away new conversations from the actor. Those
     * who may message users who can't reply are never turned away.
     */
    public static function refuses(User $recipient, User $actor): bool
    {
        return ! $recipient->is($actor)
            && $recipient->getPreference(self::REFUSE_PREFERENCE)
            && ! MessagingPermission::canMessageUsersWithoutPermission($actor);
    }

    /**
     * Nobody can message someone another extension rules out: flarum/gdpr does
     * for anonymised accounts. Recipients must be able to reply, unless the
     * actor may message users without messaging permission or, for a direct
     * message, the conversation the pair already share has been opened to
     * replies. And they must accept new conversations, unless the direct one
     * already exists. A group is new to whoever is brought into it.
     *
     * @param int[] $userIds
     */
    public function assertCanBeMessaged(User $actor, array $userIds, bool $group): void
    {
        $canMessageUsersWithoutPermission = MessagingPermission::canMessageUsersWithoutPermission($actor);

        // With their groups: whether each can reply is read off them.
        foreach (User::query()->with('groups')->whereIn('id', $userIds)->get() as $recipient) {
            if ($actor->cannot('message', $recipient)) {
                throw new ValidationException([
                    'users' => $this->translator->trans('flarum-messages.lib.recipient_unavailable_message', ['username' => $recipient->display_name]),
                ]);
            }

            $refuses = self::refuses($recipient, $actor);
            $canReply = $canMessageUsersWithoutPermission || MessagingPermission::canReply($recipient);

            if (! $refuses && $canReply) {
                continue;
            }

            $existing = $group ? null : Dialog::query()
                ->where('type', Dialog::DIRECT)
                ->whereRelation('users', 'user_id', $actor->id)
                ->whereRelation('users', 'user_id', $recipient->id)
                ->first();

            if ($refuses && ! $existing) {
                throw new ValidationException([
                    'users' => $this->translator->trans('flarum-messages.lib.recipient_refuses_message', ['username' => $recipient->display_name]),
                ]);
            }

            if (! $canReply && ! $existing?->anyone_can_reply) {
                throw new ValidationException([
                    'users' => $this->translator->trans('flarum-messages.lib.recipient_cannot_reply_message', ['username' => $recipient->display_name]),
                ]);
            }
        }
    }

    /**
     * The IDs of the recipient Groups asked for that the conversation doesn't
     * have yet, checked: well formed, no more in all than a conversation may
     * have, and each one the actor may address.
     *
     * @param int[] $existing Those the conversation already has that the actor may see.
     * @param int|null $total How many it has, hidden ones included.
     * @return int[]
     */
    public function groupIds(User $actor, mixed $input, array $existing = [], ?int $total = null): array
    {
        $groups = self::ids($input) ?? throw new ValidationException(['groups' => $this->translator->trans('flarum-messages.lib.groups_unavailable_message')]);
        $groups = array_values(array_diff($groups, $existing));

        $this->assertWithinGroupLimit(count($groups));

        if ($groups !== []) {
            $actor->assertCan(RecipientGroups::PERMISSION);

            if (count($this->groups->addressable($actor, $groups)) !== count($groups)) {
                throw new ValidationException(['groups' => $this->translator->trans('flarum-messages.lib.groups_unavailable_message')]);
            }
        }

        // Counts hidden Groups too, so only for Groups the actor may address:
        // made-up IDs would otherwise do to find out how many there are.
        $this->assertWithinGroupLimit(count($groups) + ($total ?? count($existing)));

        return $groups;
    }

    protected function assertWithinGroupLimit(int $count): void
    {
        if ($count > RecipientGroups::LIMIT) {
            throw new ValidationException(['groups' => $this->translator->trans('flarum-messages.lib.too_many_groups_message', ['count' => RecipientGroups::LIMIT])]);
        }
    }

    /**
     * The IDs in a list of {id} objects, or null unless each is a positive
     * integer.
     *
     * @return int[]|null
     */
    public static function ids(mixed $input): ?array
    {
        if (! is_array($input)) {
            return null;
        }

        foreach ($input as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            // Within an unsigned integer column, which PostgreSQL won't compare a larger number to.
            if ((! is_int($id) && ! is_string($id)) || ! preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id) || (int) $id > 4294967295) {
                return null;
            }
        }

        return array_values(array_unique(array_map('intval', array_column($input, 'id'))));
    }
}
