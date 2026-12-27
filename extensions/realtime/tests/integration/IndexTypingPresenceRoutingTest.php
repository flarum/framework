<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Group\Permission;
use Flarum\Realtime\Websocket\Channel\Channel;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\IndexTypingPresence;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The index-typing presence tracker surfaces, in each broadcast, the tag IDs the
 * receiving channel's audience may light up on the tag list. A discussion only
 * goes to the public channel if guests can see it, and to a restricted tag's
 * channel if everyone who can see that tag can see it.
 */
class IndexTypingPresenceRoutingTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-realtime');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(), // id 2
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'Member', 'name_plural' => 'Members'],
            ],
            'group_user' => [
                ['user_id' => 2, 'group_id' => 100],
            ],
            'group_permission' => [
                // Group 100 (user 2) can view restricted tag 3, but NOT tag 4.
                ['group_id' => 100, 'permission' => 'tag3.viewForum'],
            ],
            'tags' => [
                ['id' => 1, 'name' => 'Open', 'slug' => 'open', 'is_restricted' => false],
                ['id' => 2, 'name' => 'Secondary', 'slug' => 'secondary', 'is_restricted' => false],
                ['id' => 3, 'name' => 'Members', 'slug' => 'members', 'is_restricted' => true],
                ['id' => 4, 'name' => 'Staff', 'slug' => 'staff', 'is_restricted' => true],
                ['id' => 5, 'name' => 'Members child', 'slug' => 'members-child', 'is_restricted' => true, 'parent_id' => 3, 'position' => 0],
                ['id' => 6, 'name' => 'Open child', 'slug' => 'open-child', 'is_restricted' => true, 'parent_id' => 1, 'position' => 0],
                ['id' => 7, 'name' => 'Staff open child', 'slug' => 'staff-open-child', 'is_restricted' => false, 'parent_id' => 4, 'position' => 0],
                ['id' => 8, 'name' => 'Announcements', 'slug' => 'announcements', 'is_restricted' => true],
            ],
            'discussions' => [
                ...array_map(fn (int $id, array $attributes): array => $attributes + ['id' => $id, 'title' => "Discussion $id", 'slug' => "discussion-$id", 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => 1, 'first_post_id' => 0, 'comment_count' => 1, 'is_private' => 0, 'hidden_at' => null], range(3, 11), [
                    [], // 3: Members
                    ['hidden_at' => Carbon::now()->toDateTimeString()], // 4: Members, hidden
                    ['is_private' => 1], // 5: Members, private
                    ['comment_count' => 0], // 6: Members, empty
                    [], // 7: Members and its restricted child
                    [], // 8: Open and Members
                    [], // 9: Open and its restricted child
                    [], // 10: Members and an open child of Staff
                    [], // 11: Members and Announcements
                ]),
                // Guest-visible: tagged with two unrestricted tags.
                ['id' => 1, 'title' => 'Public', 'slug' => 'public', 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => 1, 'first_post_id' => 0, 'comment_count' => 1, 'is_private' => 0],
                // Restricted: tagged with two restricted tags.
                ['id' => 2, 'title' => 'Restricted', 'slug' => 'restricted', 'created_at' => Carbon::now()->toDateTimeString(), 'user_id' => 1, 'first_post_id' => 0, 'comment_count' => 1, 'is_private' => 0],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 1, 'tag_id' => 2],
                ['discussion_id' => 2, 'tag_id' => 3],
                ['discussion_id' => 2, 'tag_id' => 4],
                ['discussion_id' => 3, 'tag_id' => 3],
                ['discussion_id' => 4, 'tag_id' => 3],
                ['discussion_id' => 5, 'tag_id' => 3],
                ['discussion_id' => 6, 'tag_id' => 3],
                ['discussion_id' => 7, 'tag_id' => 3],
                ['discussion_id' => 7, 'tag_id' => 5],
                ['discussion_id' => 8, 'tag_id' => 1],
                ['discussion_id' => 8, 'tag_id' => 3],
                ['discussion_id' => 9, 'tag_id' => 1],
                ['discussion_id' => 9, 'tag_id' => 6],
                ['discussion_id' => 10, 'tag_id' => 3],
                ['discussion_id' => 10, 'tag_id' => 7],
                ['discussion_id' => 11, 'tag_id' => 3],
                ['discussion_id' => 11, 'tag_id' => 8],
            ],
        ]);
    }

    /**
     * Build a presence tracker whose Manager hands out a spy channel (always
     * "has connections") for every channel name, recording each broadcast.
     *
     * The broadcasts are collected into a shared ArrayObject so the caller sees
     * what the channel spies append (a plain array returned by value would be a
     * snapshot taken before touch() runs).
     *
     * @return array{0: IndexTypingPresence, 1: \ArrayObject<int, object>}
     */
    private function presenceCapturingBroadcasts(): array
    {
        $broadcasts = new \ArrayObject();

        $channelFor = function () use ($broadcasts): Channel {
            // A stub (not a mock) — we only need it to record broadcasts, not to
            // assert call expectations.
            $channel = $this->createStub(Channel::class);

            $channel->method('hasConnections')->willReturn(true);
            $channel->method('broadcast')->willReturnCallback(function (object $payload) use ($broadcasts): bool {
                $broadcasts->append($payload);

                return true;
            });

            return $channel;
        };

        $manager = $this->createStub(Manager::class);
        $manager->method('find')->willReturnCallback($channelFor);

        // Boot the app so the global container (used by IndexTypingPresence's
        // resolve() / Eloquent model connections) is bound to the test database.
        $this->app();

        return [new IndexTypingPresence($manager), $broadcasts];
    }

    /**
     * Like {@link presenceCapturingBroadcasts} but the presence's clock is driven by
     * a `&$clock` reference (ms), so tests can advance time deterministically to
     * exercise the rising-edge refresh / falling-edge expiry without real sleeps.
     *
     * @return array{0: IndexTypingPresence, 1: \ArrayObject<int, object>, 2: object}
     */
    private function presenceWithControllableClock(): array
    {
        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        $clock = new class() {
            public float $now = 1_000_000.0;
        };

        $controllable = new class($presence, $clock) extends IndexTypingPresence {
            public function __construct(IndexTypingPresence $inner, private readonly object $clock)
            {
                // Reuse the already-built presence's Manager.
                $reflection = new \ReflectionProperty(IndexTypingPresence::class, 'manager');
                parent::__construct($reflection->getValue($inner));
            }

            protected function now(): float
            {
                return $this->clock->now;
            }
        };

        return [$controllable, $broadcasts, $clock];
    }

    #[Test]
    public function continued_typing_re_broadcasts_the_rising_edge_to_refresh_the_dot(): void
    {
        [$presence, $broadcasts, $clock] = $this->presenceWithControllableClock();

        $presence->touch(1);            // rising edge
        $clock->now += 1000;            // 1s later — still within REFRESH window
        $presence->touch(1);            // coalesced, no broadcast
        $clock->now += 3500;            // now > REFRESH_MS since last broadcast
        $presence->touch(1);            // refresh re-broadcast

        // Two `typing:true` broadcasts: the initial rising edge and the refresh.
        $this->assertCount(2, $broadcasts);
        $this->assertTrue($broadcasts[0]->data['typing']);
        $this->assertTrue($broadcasts[1]->data['typing']);
    }

    #[Test]
    public function rapid_typing_within_the_refresh_window_stays_coalesced(): void
    {
        [$presence, $broadcasts, $clock] = $this->presenceWithControllableClock();

        $presence->touch(1);
        $clock->now += 500;
        $presence->touch(1);
        $clock->now += 500;
        $presence->touch(1);

        // All within REFRESH_MS of the first broadcast → a single rising edge.
        $this->assertCount(1, $broadcasts);
    }

    #[Test]
    public function public_discussion_routes_to_the_public_channel_with_all_its_tags(): void
    {
        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        $presence->touch(1);

        $this->assertCount(1, $broadcasts);
        $this->assertSame(IndexTypingPresence::PUBLIC_CHANNEL, $broadcasts[0]->channel);
        $this->assertSame(1, $broadcasts[0]->data['id']);
        $this->assertTrue($broadcasts[0]->data['typing']);
        // Both of the public discussion's (guest-visible) tags are surfaced.
        $this->assertEqualsCanonicalizing([1, 2], $broadcasts[0]->data['tags']);
    }

    /**
     * @return array<string, int[]> Channel name => the tag IDs it was sent.
     */
    private function restrictedRouting(int $discussionId): array
    {
        $this->setting('flarum-realtime.index-typing-indicator-restricted', '1');

        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        $presence->touch($discussionId);

        $byChannel = [];
        foreach ($broadcasts as $payload) {
            $tagIds = $payload->data['tags'];
            sort($tagIds);
            $byChannel[$payload->channel] = $tagIds;
        }

        return $byChannel;
    }

    #[Test]
    public function restricted_discussion_routes_to_its_tag(): void
    {
        $this->assertSame([IndexTypingPresence::tagChannel(3) => [3]], $this->restrictedRouting(3));
    }

    #[Test]
    #[TestWith([2], 'in two unrelated restricted tags')]
    #[TestWith([4], 'hidden')]
    #[TestWith([5], 'private')]
    #[TestWith([6], 'without comments')]
    #[TestWith([10], 'in an open child of an unrelated restricted tag')]
    #[TestWith([11], 'in a second restricted tag')]
    public function restricted_discussion_some_of_the_tags_audience_cannot_see_is_not_surfaced(int $discussionId): void
    {
        $this->assertArrayNotHasKey(IndexTypingPresence::tagChannel(3), $this->restrictedRouting($discussionId));

        $this->assertUserSees(false, $discussionId);
    }

    #[Test]
    public function tag_only_admins_can_see_is_sent_all_its_discussions(): void
    {
        $this->assertSame([IndexTypingPresence::tagChannel(4) => [3, 4]], $this->restrictedRouting(2));
    }

    #[Test]
    #[TestWith(['tag8.viewForum'])]
    #[TestWith(['tag8.discussion.viewForum'])]
    public function discussion_in_two_restricted_tags_the_same_group_can_see_routes_to_both(string $permission): void
    {
        $this->prepareDatabase(['group_permission' => [['group_id' => 100, 'permission' => $permission]]]);

        $this->assertSame([
            IndexTypingPresence::tagChannel(3) => [3, 8],
            IndexTypingPresence::tagChannel(8) => [3, 8],
        ], $this->restrictedRouting(11));
        $this->assertUserSees(true, 11);
    }

    #[Test]
    public function every_group_that_can_see_the_tag_must_see_the_others(): void
    {
        $this->prepareDatabase([
            Group::class => [['id' => 101, 'name_singular' => 'Other', 'name_plural' => 'Others']],
            'group_permission' => [
                ['group_id' => 101, 'permission' => 'tag3.viewForum'],
                ['group_id' => 101, 'permission' => 'tag8.viewForum'],
            ],
        ]);

        $this->assertSame([IndexTypingPresence::tagChannel(8) => [3, 8]], $this->restrictedRouting(11));
    }

    #[Test]
    public function discussion_in_a_restricted_tag_and_its_restricted_child_routes_to_the_child(): void
    {
        $this->prepareDatabase([
            Group::class => [['id' => 102, 'name_singular' => 'Child', 'name_plural' => 'Children']],
            'group_permission' => [['group_id' => 102, 'permission' => 'tag5.viewForum']],
        ]);

        // Seeing the child takes access to its parent, but not the other way around.
        $this->assertSame([IndexTypingPresence::tagChannel(5) => [3, 5]], $this->restrictedRouting(7));
    }

    #[Test]
    #[TestWith([8, 3])]
    #[TestWith([9, 6])]
    public function discussion_also_in_an_open_tag_routes_to_the_restricted_one(int $discussionId, int $tagId): void
    {
        $this->assertSame([IndexTypingPresence::tagChannel($tagId) => [1, $tagId]], $this->restrictedRouting($discussionId));
    }

    #[Test]
    public function discussion_also_in_an_open_tag_routes_to_the_restricted_one_when_only_members_see_open_tags(): void
    {
        $this->replaceViewForumWith([['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum']]);

        $this->assertSame([IndexTypingPresence::tagChannel(3) => [1, 3]], $this->restrictedRouting(8));
        $this->assertUserSees(true, 8);
    }

    #[Test]
    public function discussion_also_in_an_open_tag_is_not_surfaced_when_the_tags_audience_may_not_see_open_tags(): void
    {
        $this->replaceViewForumWith([]);

        $this->assertSame([], $this->restrictedRouting(8));
        $this->assertUserSees(false, 8);
        $this->assertUserSees(true, 3);

        // Seeing tag 6 takes access to its open parent.
        $this->assertSame([IndexTypingPresence::tagChannel(6) => [1, 6]], $this->restrictedRouting(9));
    }

    #[Test]
    public function tag_guests_can_see_does_not_count_on_what_only_members_hold(): void
    {
        $this->replaceViewForumWith([
            ['group_id' => Group::GUEST_ID, 'permission' => 'tag3.viewForum'],
            ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
        ]);

        $this->assertSame([], $this->restrictedRouting(8));
    }

    #[Test]
    public function discussion_also_in_a_restricted_tag_everyone_can_see_routes_to_the_other(): void
    {
        $this->replaceViewForumWith([
            ['group_id' => Group::GUEST_ID, 'permission' => 'viewForum'],
            ['group_id' => Group::GUEST_ID, 'permission' => 'tag8.viewForum'],
        ]);

        $this->assertSame([IndexTypingPresence::tagChannel(3) => [3, 8]], $this->restrictedRouting(11));
        $this->assertUserSees(true, 11);
    }

    /**
     * @param array<int, array{group_id: int, permission: string}> $permissions
     */
    private function replaceViewForumWith(array $permissions): void
    {
        // Before booting: settings are only written then.
        $this->setting('flarum-realtime.index-typing-indicator-restricted', '1');
        // Seeing only some tags would otherwise deny the whole forum.
        $this->setting('flarum-tags.min_primary_tags', '0');
        $this->setting('flarum-tags.min_secondary_tags', '0');

        $this->app();

        Permission::query()->where('permission', 'viewForum')->delete();
        Permission::query()->insert($permissions);
    }

    private function assertUserSees(bool $expected, int $discussionId): void
    {
        $this->assertSame($expected, Discussion::whereVisibleTo(User::findOrFail(2))->whereKey($discussionId)->exists());
    }

    #[Test]
    public function restricted_discussion_is_not_surfaced_when_the_setting_is_off(): void
    {
        // Setting defaults off; no restricted routing, so nothing is broadcast.
        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        $presence->touch(3);

        $this->assertCount(0, $broadcasts);
    }

    #[Test]
    public function compose_typing_routes_public_tags_to_the_public_channel(): void
    {
        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        // User 2 composing a new discussion in the public tag 1.
        $presence->touchTags(2, [1]);

        $this->assertCount(1, $broadcasts);
        $this->assertSame(IndexTypingPresence::PUBLIC_CHANNEL, $broadcasts[0]->channel);
        $this->assertSame([1], $broadcasts[0]->data['tags']);
        $this->assertTrue($broadcasts[0]->data['typing']);
        // Anyone may listen, so nothing may say who is typing.
        $this->assertEqualsCanonicalizing(['source', 'typing', 'tags'], array_keys($broadcasts[0]->data));
        $this->assertSame(IndexTypingPresence::PUBLIC_CHANNEL, $broadcasts[0]->data['source']);
    }

    #[Test]
    public function compose_typing_by_different_users_is_indistinguishable(): void
    {
        [$presence, $broadcasts, $clock] = $this->presenceWithControllableClock();

        $presence->touchTags(1, [1]);
        $clock->now += 10000;
        $presence->sweep();
        $presence->touchTags(2, [1]);

        $this->assertCount(3, $broadcasts);
        $this->assertEquals($broadcasts[0], $broadcasts[2]);
    }

    #[Test]
    public function compose_typing_stays_on_until_the_last_user_in_the_tag_stops(): void
    {
        [$presence, $broadcasts, $clock] = $this->presenceWithControllableClock();

        $presence->touchTags(1, [1]);
        $clock->now += 2000;
        $presence->touchTags(2, [1]);
        $clock->now += 5000;
        // User 1 has been idle for longer than the expiry, user 2 hasn't.
        $presence->sweep();

        $this->assertNotContains(false, array_map(fn ($payload) => $payload->data['typing'], $broadcasts->getArrayCopy()));

        $clock->now += 2000;
        $presence->sweep();

        $this->assertFalse($broadcasts[count($broadcasts) - 1]->data['typing']);
        $this->assertSame([1], $broadcasts[count($broadcasts) - 1]->data['tags']);
    }

    #[Test]
    public function compose_typing_in_a_restricted_tag_is_not_surfaced_when_the_setting_is_off(): void
    {
        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        $presence->touchTags(2, [3]);

        $this->assertCount(0, $broadcasts);
    }

    #[Test]
    public function nothing_is_surfaced_when_the_typing_dots_are_off(): void
    {
        $this->setting('flarum-realtime.index-typing-indicator', '0');
        $this->setting('flarum-realtime.index-typing-indicator-restricted', '1');

        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        $presence->touch(1);
        $presence->touch(2);
        $presence->touchTags(2, [1, 3]);

        $this->assertCount(0, $broadcasts);
    }

    #[Test]
    public function compose_typing_routes_a_visible_restricted_tag_to_its_channel(): void
    {
        $this->setting('flarum-realtime.index-typing-indicator-restricted', '1');

        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        // Tag 3 is restricted but user 2 can view it.
        $presence->touchTags(2, [3]);

        $this->assertCount(1, $broadcasts);
        $this->assertSame(IndexTypingPresence::tagChannel(3), $broadcasts[0]->channel);
        $this->assertSame([3], $broadcasts[0]->data['tags']);
    }

    #[Test]
    public function compose_typing_drops_a_restricted_tag_the_actor_cannot_see(): void
    {
        $this->setting('flarum-realtime.index-typing-indicator-restricted', '1');

        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        // Tag 4 is restricted and user 2 CANNOT see it: claiming it must be ignored,
        // never broadcast — otherwise a client could disclose activity in a tag it
        // has no access to.
        $presence->touchTags(2, [4]);

        $this->assertCount(0, $broadcasts);
    }

    /**
     * @param int[] $selected
     * @param int[] $sent
     */
    #[Test]
    #[TestWith([1, [1, 2], 'public-index-typing', [1, 2]], 'open tags')]
    #[TestWith([2, [1, 3], 'private-index-typing-tag=3', [1, 3]], 'open and restricted')]
    #[TestWith([1, [3, 4], 'private-index-typing-tag=4', [3, 4]], 'second tag only admins can see')]
    #[TestWith([2, [1, 3, 4], 'private-index-typing-tag=3', [1, 3]], 'a claimed tag the actor cannot see')]
    public function compose_typing_only_reaches_those_who_could_see_the_discussion(int $userId, array $selected, string $channel, array $sent): void
    {
        $this->setting('flarum-realtime.index-typing-indicator-restricted', '1');

        [$presence, $broadcasts, $clock] = $this->presenceWithControllableClock();

        $presence->touchTags($userId, $selected);
        $clock->now += 10000;
        $presence->sweep();

        // One message per channel for each edge, however many tags are selected.
        $this->assertCount(2, $broadcasts);

        foreach ($broadcasts as $i => $payload) {
            $this->assertSame($channel, $payload->channel);
            // Clients clear dots by source, and the same tag can be lit from another channel.
            $this->assertSame($channel, $payload->data['source']);
            $this->assertSame($i === 0, $payload->data['typing']);
            $this->assertEqualsCanonicalizing($sent, $payload->data['tags']);
        }
    }

    #[Test]
    public function compose_typing_is_not_public_when_guests_cannot_view_discussions(): void
    {
        // Guests see no restricted secondary tag, so they fall short of the minimum.
        $this->setting('flarum-tags.min_secondary_tags', '1');

        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        \Flarum\Tags\Tag::query()->whereNull('position')->update(['is_restricted' => true]);
        \Flarum\Tags\Tag::query()->whereKey(1)->update(['is_restricted' => false, 'position' => 0]);

        $this->assertFalse((new \Flarum\User\Guest)->can('viewForum'));

        $presence->touchTags(1, [1]);

        $this->assertCount(0, $broadcasts);
    }

    #[Test]
    public function compose_typing_in_an_open_and_a_restricted_tag_is_not_shown_to_guests(): void
    {
        [$presence, $broadcasts] = $this->presenceCapturingBroadcasts();

        $presence->touchTags(2, [1, 3]);

        $this->assertCount(0, $broadcasts);
    }
}
