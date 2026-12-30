<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Api;

use Flarum\Api\Context;
use Flarum\Database\Eloquent\Collection;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\User\User;

/**
 * Whom notices of people and Groups coming and going name: those in their
 * data the actor may see. For a page of messages at once, rather than a
 * query per notice.
 */
class LoadNoticeSubjects
{
    public function __invoke(Context $context, mixed $data): void
    {
        $messages = [];

        foreach (is_array($data) ? ($data['models'] ?? []) : [$data] as $message) {
            if ($message instanceof DialogMessage && ! $message->isComment()) {
                $messages[] = $message;
            }
        }

        self::load($messages, $context->getActor());
    }

    /**
     * @param DialogMessage[] $messages
     */
    public static function load(array $messages, User $actor): void
    {
        $userIds = $groupIds = [];

        foreach ($messages as $message) {
            $userIds = [...$userIds, ...self::idsIn($message, 'users')];
            $groupIds = [...$groupIds, ...self::idsIn($message, 'groups')];
        }

        // Serialising a user reads their groups for those who may edit them.
        $users = $userIds !== [] ? User::whereVisibleTo($actor)->with('groups')->whereIn('id', array_unique($userIds))->get()->keyBy('id') : new Collection();
        $groups = $groupIds !== [] ? Group::whereVisibleTo($actor)->whereIn('id', array_unique($groupIds))->get()->keyBy('id') : new Collection();

        foreach ($messages as $message) {
            $message->setRelation('eventUsers', new Collection($users->only(self::idsIn($message, 'users'))->values()->all()));
            $message->setRelation('eventGroups', new Collection($groups->only(self::idsIn($message, 'groups'))->values()->all()));
        }
    }

    /** @return int[] */
    protected static function idsIn(DialogMessage $message, string $key): array
    {
        $ids = $message->eventData()[$key] ?? [];

        return is_array($ids) ? array_values(array_filter(array_map('intval', array_filter($ids, 'is_numeric')))) : [];
    }

    /**
     * One notice's subjects, loaded now unless they were for its page.
     *
     * @return array<int, User|Group>
     */
    public static function of(DialogMessage $message, User $actor, string $relation): array
    {
        if (! $message->relationLoaded($relation)) {
            self::load([$message], $actor);
        }

        return $message->getRelation($relation)->all();
    }

    /**
     * The notices among conversations' last messages, for a list of them.
     */
    public static function forDialogs(Context $context, mixed $data): void
    {
        $include = $context->request->getQueryParams()['include'] ?? '';
        $include = is_array($include) ? implode(',', $include) : (string) $include;

        // Notice data names its Groups even when the subjects aren't included.
        if (! str_contains($include, 'lastMessage')) {
            return;
        }

        $dialogs = new Collection(array_filter(is_array($data) ? [...($data['models'] ?? [])] : [$data], fn ($dialog): bool => $dialog instanceof Dialog));
        $dialogs->loadMissing('lastMessage');

        self::load($dialogs->pluck('lastMessage')->filter(fn ($message): bool => $message instanceof DialogMessage && ! $message->isComment())->all(), $context->getActor());
    }
}
