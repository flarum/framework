<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket;

use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Group\Permission;
use Flarum\Group\PermissionCache;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Illuminate\Database\ConnectionInterface;

/**
 * Tracks which discussions currently have someone typing, and broadcasts a
 * coalesced, presence-only signal to the index channels so the discussion list
 * can show an ambient "someone is typing here" dot.
 *
 * This runs in-process inside the long-lived websocket server (see ServeCommand),
 * so state is a plain in-memory map — no Redis or DB needed. The raw `client-typing`
 * firehose (one event every 2–3s per typer, carrying the typer's name) is never
 * relayed to the list. Instead we emit at most one `index-typing` event per
 * discussion per typing burst:
 *
 *   - rising edge  → { id, typing: true }  when a discussion goes from idle to typing
 *   - falling edge → { id, typing: false } when TTL elapses with no further pings
 *
 * No display name or user id is ever included — the list only needs to know *that*
 * someone is typing, not *who*. Opening the discussion reveals who, via the existing
 * permission-checked TypingIndicator.
 */
class IndexTypingPresence
{
    /**
     * The single public channel guest-visible discussions are surfaced on.
     * Presence-only payload, so a public channel is safe.
     */
    public const PUBLIC_CHANNEL = 'public-index-typing';

    /**
     * Channel name for a restricted tag's typing presence. Who may subscribe is
     * decided in DefaultChannels, which discussions are sent in {@link restrictedChannels}.
     */
    public static function tagChannel(int $tagId): string
    {
        return "private-index-typing-tag=$tagId";
    }

    /**
     * A discussion is considered "still being typed in" for this many ms after the
     * last `client-typing` ping. Mirrors the frontend TypingState EXPIRY_MS so the
     * dot and the in-discussion indicator clear on the same cadence.
     */
    protected const EXPIRY_MS = 6000;

    /**
     * While typing continues, re-broadcast the (still-true) rising edge at least this
     * often. The frontend dot self-clears EXPIRY_MS after the last signal it received,
     * but we coalesce a typing burst into a single rising edge — so without a periodic
     * refresh the dot would vanish mid-typing once EXPIRY_MS elapsed. Re-announcing
     * comfortably inside that window keeps the dot alive for as long as the typing does.
     */
    protected const REFRESH_MS = 3000;

    /**
     * The set of channels a discussion's presence routes to is cached this many ms,
     * so a repeated typing burst on the same discussion doesn't re-query the database.
     */
    protected const ROUTING_TTL_MS = 30000;

    /**
     * discussionId => timestamp (ms) of the most recent typing ping.
     */
    protected array $lastSeen = [];

    /**
     * Key => timestamp (ms) of the most recent rising-edge broadcast for that key
     * (discussion id, or "{channel}:{tagId}" for compose typing). Used to re-announce
     * a still-active typer before the frontend's dot TTL elapses. See REFRESH_MS.
     */
    protected array $lastBroadcast = [];

    /**
     * discussionId => [array<string, int[]> $channels, float $cachedAt]. Maps each
     * channel a discussion's typing presence is broadcast to → the tag IDs that
     * channel's audience may see lit up on the tag list. Empty if it can't be surfaced.
     */
    protected array $routing = [];

    /**
     * channel => tagId => timestamp (ms) of the most recent ping from anyone composing
     * a *new* discussion in that tag — there's no discussion id yet, so the client tells
     * us which tags it has selected. Not kept per user: a tag stays lit until its last
     * composer stops, so nothing sent needs to tell composers apart.
     *
     * @var array<string, array<int, float>>
     */
    protected array $tagLastSeen = [];

    protected ?bool $enabled = null;

    protected ?bool $restrictedEnabled = null;

    public function __construct(protected Manager $manager)
    {
    }

    /**
     * Record a typing ping for a discussion. Broadcasts a rising-edge signal only
     * when the discussion was previously idle; repeat pings during an active burst
     * are coalesced (no broadcast).
     *
     * A discussion that can't be surfaced anywhere (see {@link resolveChannels}) never
     * emits a signal — surfacing its ID/activity on a channel whose audience can't see
     * it would leak it.
     */
    public function touch(int $discussionId): void
    {
        if (empty($this->channelsFor($discussionId))) {
            return;
        }

        $now = $this->now();
        $wasActive = $this->isActive($discussionId, $now);

        $this->lastSeen[$discussionId] = $now;

        // Rising edge when newly active, or a periodic refresh while typing continues
        // (see REFRESH_MS) so the frontend dot doesn't self-clear mid-typing.
        if (! $wasActive || $this->needsRefresh($discussionId, $now)) {
            $this->lastBroadcast[$discussionId] = $now;
            $this->broadcast($discussionId, true);
        }
    }

    /**
     * Whether a still-active typer's rising edge should be re-broadcast because the
     * last one is old enough that the frontend dot is about to self-clear.
     */
    protected function needsRefresh(int|string $key, float $now): bool
    {
        return ! isset($this->lastBroadcast[$key])
            || ($now - $this->lastBroadcast[$key]) >= self::REFRESH_MS;
    }

    /**
     * Record that a user is composing a *new* discussion in the given tags. Unlike
     * {@link touch}, there's no discussion yet, so the client tells us which tags it
     * has selected and we re-authorise each against the actor before surfacing it —
     * the IDs are client-supplied, so trusting them blindly would let a user light up
     * (and thus disclose activity in) a restricted tag they can't see.
     *
     * Each tag coalesces independently per channel: a rising-edge signal is emitted
     * only when nobody was composing in it, and the falling edge is emitted by {@link sweep}
     * once everyone's pings stop. Tags the actor can't see are dropped, and the rest
     * only go to channels whose whole audience could see a discussion in all of them.
     *
     * @param int[] $claimedTagIds
     */
    public function touchTags(int $userId, array $claimedTagIds): void
    {
        if (! $this->enabled() || ! class_exists(\Flarum\Tags\Tag::class) || $claimedTagIds === []) {
            return;
        }

        $now = $this->now();

        foreach ($this->composeChannels($this->visibleTags($userId, $claimedTagIds)) as $channelName => $tagIds) {
            $due = [];

            foreach ($tagIds as $tagId) {
                $key = "$channelName:$tagId";
                $wasActive = $this->isTagActive($channelName, $tagId, $now);

                $this->tagLastSeen[$channelName][$tagId] = $now;

                // Rising edge, or a periodic refresh while compose typing continues, so
                // the dot doesn't self-clear mid-typing (mirrors touch()).
                if (! $wasActive || $this->needsRefresh($key, $now)) {
                    $this->lastBroadcast[$key] = $now;
                    $due[] = $tagId;
                }
            }

            $this->broadcastTagTyping($channelName, $due, true);
        }
    }

    /**
     * Filter client-claimed tag IDs to those the actor may actually see, so a restricted
     * tag is never surfaced to (or on behalf of) someone who can't see it.
     *
     * @param int[] $claimedTagIds
     * @return int[]
     */
    protected function visibleTags(int $userId, array $claimedTagIds): array
    {
        $actor = \Flarum\User\User::query()->find($userId) ?? new Guest;

        return \Flarum\Tags\Tag::whereVisibleTo($actor)
            ->whereIn('id', array_map('intval', $claimedTagIds))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    protected function isTagActive(string $channelName, int $tagId, float $now): bool
    {
        return isset($this->tagLastSeen[$channelName][$tagId])
            && ($now - $this->tagLastSeen[$channelName][$tagId]) < self::EXPIRY_MS;
    }

    /**
     * The channels whose whole audience could see a new discussion in these tags,
     * mapped to those tags. The counterpart of {@link resolveChannels}.
     *
     * @param int[] $tagIds
     * @return array<string, int[]>
     */
    protected function composeChannels(array $tagIds): array
    {
        if ($tagIds === []) {
            return [];
        }

        $guest = new Guest;

        // Seeing the tags isn't enough: Tags refuses `viewForum`, and with it every
        // discussion, to someone who sees fewer tags than a discussion must have.
        if ($guest->can('viewForum')
            && \Flarum\Tags\Tag::whereVisibleTo($guest)->whereIn('id', $tagIds)->count() === count($tagIds)) {
            return [self::PUBLIC_CHANNEL => $tagIds];
        }

        return $this->restrictedEnabled() ? $this->restrictedTagChannels($tagIds) : [];
    }

    /**
     * Broadcast a compose-typing signal for (already-authorised) tags. Must carry
     * nothing about who is composing.
     *
     * @param int[] $tagIds
     */
    protected function broadcastTagTyping(string $channelName, array $tagIds, bool $typing): void
    {
        if ($tagIds === []) {
            return;
        }

        $channel = $this->manager->find($channelName);

        if (! $channel || ! $channel->hasConnections()) {
            return;
        }

        $channel->broadcast((object) [
            'event' => 'index-typing',
            'channel' => $channelName,
            'data' => [
                // The client keeps a tag lit until every source has stopped, and can
                // hear about the same tag on several channels.
                'source' => $channelName,
                'typing' => $typing,
                'tags' => $tagIds,
            ],
        ]);
    }

    /**
     * The channels a discussion's typing presence should be broadcast to, each
     * mapped to the tag IDs that channel's audience may see lit up on the tag list.
     * Cached briefly so a typing burst doesn't re-query.
     *
     * @return array<string, int[]>
     */
    protected function channelsFor(int $discussionId): array
    {
        $now = $this->now();

        if (isset($this->routing[$discussionId])
            && ($now - $this->routing[$discussionId][1]) < self::ROUTING_TTL_MS) {
            return $this->routing[$discussionId][0];
        }

        $channels = $this->resolveChannels($discussionId);
        $this->routing[$discussionId] = [$channels, $now];

        return $channels;
    }

    /**
     * Resolve the channel → visible-tag-IDs map for a discussion.
     *
     * The tag IDs are surfaced in the broadcast so the tag list can light up the
     * tags a typing discussion belongs to. A channel only carries a discussion its
     * whole audience can see, so they can see all of its tags too.
     *
     * @return array<string, int[]>
     */
    protected function resolveChannels(int $discussionId): array
    {
        if (! $this->enabled()) {
            return [];
        }

        if (Discussion::whereVisibleTo(new Guest)->where('id', $discussionId)->exists()) {
            $tagIds = class_exists(\Flarum\Tags\Tag::class)
                ? $this->tagIdsFor($discussionId)
                : [];

            return [self::PUBLIC_CHANNEL => $tagIds];
        }

        if (! $this->restrictedEnabled() || ! class_exists(\Flarum\Tags\Tag::class)) {
            return [];
        }

        return $this->restrictedChannels($discussionId);
    }

    /**
     * The channels of the discussion's restricted tags whose whole audience can see
     * the discussion. Nothing is checked per subscriber, which would take a query for
     * each of them, so a discussion only some of them can see (hidden, private, empty,
     * or also in a tag they may not have access to) isn't surfaced.
     *
     * @return array<string, int[]>
     */
    protected function restrictedChannels(int $discussionId): array
    {
        $listed = Discussion::query()
            ->whereKey($discussionId)
            ->whereNull('hidden_at')
            ->where('is_private', false)
            ->where('comment_count', '>', 0)
            ->exists();

        if (! $listed) {
            return [];
        }

        return $this->restrictedTagChannels($this->tagIdsFor($discussionId));
    }

    /**
     * The channels of the restricted ones among these tags whose whole audience can
     * see all of them.
     *
     * @param int[] $tagIds
     * @return array<string, int[]>
     */
    protected function restrictedTagChannels(array $tagIds): array
    {
        $tags = \Flarum\Tags\Tag::query()->with('parent')->whereIn('id', $tagIds)->get();
        $restricted = $tags->where('is_restricted', true);

        if ($restricted->isEmpty()) {
            return [];
        }

        $needed = $tags->flatMap(fn (\Flarum\Tags\Tag $tag): array => $this->permissionsToSee($tag))->unique();
        $channels = [];

        foreach ($restricted as $tag) {
            if ($this->audienceHolds($tag, $needed->all())) {
                $channels[self::tagChannel($tag->id)] = $tagIds;
            }
        }

        return $channels;
    }

    /**
     * Whether everyone who can see the restricted tag holds all these permissions.
     *
     * Other than admins, who hold them all, they have the tag's permission from one
     * of the groups that grant it. Whoever is in a group is also a member, and
     * everyone has what guests have.
     *
     * @param string[] $permissions
     */
    protected function audienceHolds(\Flarum\Tags\Tag $tag, array $permissions): bool
    {
        $granted = $this->viewPermissionsByGroup();
        $guests = $granted[Group::GUEST_ID] ?? [];
        $members = $granted[Group::MEMBER_ID] ?? [];

        foreach ($granted as $groupId => $held) {
            if (! in_array("tag$tag->id.viewForum", $held, true)) {
                continue;
            }

            $held = [...$held, ...$guests, ...$this->permissionsToSee($tag)];

            if ($groupId !== Group::GUEST_ID) {
                $held = [...$held, ...$members];
            }

            if (array_diff($permissions, $held)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Seeing a tag takes permission for it and for its parent, as in the tags
     * extension's Tag::scopeWhereHasPermission().
     *
     * @return string[]
     */
    protected function permissionsToSee(\Flarum\Tags\Tag $tag): array
    {
        return array_map(
            fn (\Flarum\Tags\Tag $tag): string => $tag->is_restricted ? "tag$tag->id.viewForum" : 'viewForum',
            array_filter([$tag, $tag->parent])
        );
    }

    /**
     * @return array<int, string[]> Group ID => permissions to view the forum or a tag.
     */
    protected function viewPermissionsByGroup(): array
    {
        // The daemon flushes this cache every few seconds.
        return resolve(PermissionCache::class)->remember([], 'flarum-realtime.view-permissions', fn () => Permission::query()
            ->where('permission', 'like', '%viewForum')
            ->get()
            ->groupBy('group_id')
            // The tags extension accepts either name.
            ->map(fn ($permissions) => $permissions->map(fn (Permission $permission) => str_replace('discussion.', '', $permission->permission))->all())
            ->all());
    }

    /**
     * @return int[]
     */
    protected function tagIdsFor(int $discussionId): array
    {
        return resolve(ConnectionInterface::class)
            ->table('discussion_tag')
            ->where('discussion_id', $discussionId)
            ->pluck('tag_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    protected function enabled(): bool
    {
        return $this->enabled ??= (bool) resolve(SettingsRepositoryInterface::class)
            ->get('flarum-realtime.index-typing-indicator');
    }

    protected function restrictedEnabled(): bool
    {
        if ($this->restrictedEnabled === null) {
            $this->restrictedEnabled = (bool) resolve(SettingsRepositoryInterface::class)
                ->get('flarum-realtime.index-typing-indicator-restricted');
        }

        return $this->restrictedEnabled;
    }

    /**
     * Expire discussions whose last ping is older than the TTL, broadcasting a
     * falling-edge signal for each. Call periodically from the server event loop.
     */
    public function sweep(): void
    {
        $now = $this->now();

        foreach ($this->lastSeen as $discussionId => $lastSeen) {
            if (! $this->isActive($discussionId, $now)) {
                unset($this->lastSeen[$discussionId], $this->lastBroadcast[$discussionId]);
                $this->broadcast($discussionId, false);
            }
        }

        // Falling edge for new-discussion compose typing.
        foreach ($this->tagLastSeen as $channelName => $tags) {
            $expired = [];

            foreach (array_keys($tags) as $tagId) {
                if (! $this->isTagActive($channelName, $tagId, $now)) {
                    unset($this->tagLastSeen[$channelName][$tagId], $this->lastBroadcast["$channelName:$tagId"]);
                    $expired[] = $tagId;
                }
            }

            $this->broadcastTagTyping($channelName, $expired, false);
        }

        // Evict expired routing entries so the cache doesn't grow unbounded over
        // the lifetime of the long-running server process.
        foreach ($this->routing as $discussionId => [$channels, $cachedAt]) {
            if (($now - $cachedAt) >= self::ROUTING_TTL_MS) {
                unset($this->routing[$discussionId]);
            }
        }
    }

    protected function isActive(int $discussionId, float $now): bool
    {
        return isset($this->lastSeen[$discussionId])
            && ($now - $this->lastSeen[$discussionId]) < self::EXPIRY_MS;
    }

    protected function broadcast(int $discussionId, bool $typing): void
    {
        foreach ($this->channelsFor($discussionId) as $channelName => $tagIds) {
            $channel = $this->manager->find($channelName);

            // Only allocate work if someone is actually listening on the list.
            if (! $channel || ! $channel->hasConnections()) {
                continue;
            }

            $channel->broadcast((object) [
                'event' => 'index-typing',
                'channel' => $channelName,
                'data' => [
                    'id' => $discussionId,
                    'typing' => $typing,
                    // The tags this channel's audience may see lit up on the tag list.
                    'tags' => $tagIds,
                ],
            ]);
        }
    }

    protected function now(): float
    {
        return microtime(true) * 1000;
    }
}
