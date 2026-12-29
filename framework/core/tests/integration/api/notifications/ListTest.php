<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\notifications;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Filter\NotificationSearcher;
use Flarum\Notification\Notification;
use Flarum\Notification\NotificationRepository;
use Flarum\Post\Post;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\SearchCriteria;
use Flarum\Search\SearchManager;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ListTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'other', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'other@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Foo', 'comment_count' => 1, 'user_id' => 2],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => 'Foo'],
            ],
            Notification::class => [
                ['id' => 1, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'discussionRenamed', 'subject_id' => 1, 'read_at' => null, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function disallows_index_for_guest()
    {
        $response = $this->send(
            $this->request('GET', '/api/notifications')
        );

        $this->assertEquals(401, $response->getStatusCode());
    }

    #[Test]
    public function shows_index_for_user()
    {
        $response = $this->send(
            $this->request('GET', '/api/notifications', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_page_that_cannot_be_read_leaves_notifications_unread()
    {
        $response = $this->send(
            $this->request('GET', '/api/notifications', [
                'authenticatedAs' => 2,
            ])->withQueryParams(['page' => ['offset' => '2x']])
        );

        $this->assertEquals(400, $response->getStatusCode());
        $this->assertNull(User::query()->findOrFail(2)->read_notifications_at);
    }

    #[Test]
    public function listing_only_returns_own_notifications()
    {
        // User 3 has no notifications — the listing must not return user 2's notification.
        $response = $this->send(
            $this->request('GET', '/api/notifications', [
                'authenticatedAs' => 3,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);
        $ids = array_column($body['data'], 'id');

        $this->assertNotContains('1', $ids);
        $this->assertEmpty($ids);
    }

    #[Test]
    public function index_does_not_fail_when_a_subject_type_has_no_discussion_relationship()
    {
        // Registering a notification type whose subject (User) has no discussion
        // relationship must not make the endpoint reject its own default include.
        // Before the fix, `subject.discussion` was added purely because more than
        // one subject type was registered, and the include validator then threw
        // "Invalid include [subject.discussion]" (a 400) for every request.
        $this->extend(
            (new Extend\Notification())->type(UserSubjectBlueprint::class, ['alert'])
        );

        $response = $this->send(
            $this->request('GET', '/api/notifications', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function subject_discussion_is_still_included_when_a_subject_type_has_a_discussion_relationship()
    {
        // A Post subject does have a discussion relationship, so `subject.discussion`
        // remains a valid default include and the discussion is still eager-loaded.
        $this->extend(
            (new Extend\Notification())->type(PostSubjectBlueprint::class, ['alert'])
        );

        $this->prepareDatabase([
            Notification::class => [
                ['id' => 2, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'postSubjectBlueprint', 'subject_id' => 1, 'read_at' => null, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api/notifications', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);
        $included = array_map(fn (array $resource): string => $resource['type'].':'.$resource['id'], $body['included'] ?? []);

        $this->assertContains('discussions:1', $included, 'The post subject\'s discussion should be eager-loaded.');
    }

    #[Test]
    public function subject_discussion_state_is_batch_loaded_without_an_n_plus_one()
    {
        // With Post-subject notifications, each notification's subject.discussion
        // exposes a per-actor `state`. It must be eager-loaded in a single batched
        // query, not one query per notification (the n+1 this PR also mitigates).
        $this->extend(
            (new Extend\Notification())->type(PostSubjectBlueprint::class, ['alert'])
        );

        $count = 8;
        $discussions = [];
        $posts = [];
        $notifications = [];
        $discussionUser = [];

        for ($i = 0; $i < $count; $i++) {
            $id = 10 + $i;
            $discussions[] = ['id' => $id, 'title' => 'D'.$id, 'comment_count' => 1, 'user_id' => 2, 'first_post_id' => $id];
            $posts[] = ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>x</p></t>'];
            $notifications[] = ['id' => $id, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'postSubjectBlueprint', 'subject_id' => $id, 'read_at' => null, 'created_at' => Carbon::now()];
            $discussionUser[] = ['user_id' => 2, 'discussion_id' => $id, 'last_read_post_number' => 1];
        }

        $this->prepareDatabase([
            Discussion::class => $discussions,
            Post::class => $posts,
            Notification::class => $notifications,
            'discussion_user' => $discussionUser,
        ]);

        $this->app();

        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $batchedLoads = 0;
        $individualLoads = 0;

        foreach ($db->getQueryLog() as $query) {
            if (stripos($query['query'], 'discussion_user') === false) {
                continue;
            }

            if (stripos($query['query'], ' in (') !== false) {
                $batchedLoads++;
            } else {
                $individualLoads++;
            }
        }

        $db->disableQueryLog();

        $this->assertSame(
            0,
            $individualLoads,
            "Discussion states were loaded individually ($individualLoads times) instead of a single batched query — an n+1 on the notifications index."
        );
        $this->assertGreaterThanOrEqual(1, $batchedLoads, 'Expected the discussion states to be eager-loaded in a single batched query.');
    }

    #[Test]
    public function first_page_links_to_the_next_when_more_notifications_exist()
    {
        $this->seedRenamedDiscussionNotifications(25);

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);

        $this->assertCount(20, $body['data']);
        $this->assertArrayHasKey('next', $body['links']);
    }

    #[Test]
    public function second_page_returns_the_remaining_notifications()
    {
        $this->seedRenamedDiscussionNotifications(25);

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
                ->withQueryParams(['page' => ['offset' => 20]])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);

        // 26 in all: the 25 seeded, plus the newest one from setUp().
        $this->assertEquals(['119', '120', '121', '122', '123', '124'], array_column($body['data'], 'id'));
        $this->assertArrayNotHasKey('next', $body['links']);
    }

    #[Test]
    public function notifications_about_the_same_subject_count_once_towards_a_page()
    {
        $this->seedRenamedDiscussionNotifications(25);

        // An older, already-read notification on each of the same discussions,
        // inserted earlier so with a lower id. Each pair groups into one entry,
        // so the pages must still split at 20 entries, not 20 rows.
        $older = [];

        for ($i = 0; $i < 25; $i++) {
            $older[] = ['id' => 50 + $i, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'discussionRenamed', 'subject_id' => 100 + $i, 'read_at' => Carbon::now(), 'created_at' => Carbon::now()->subDays(1)->subMinutes($i)];
        }

        $this->prepareDatabase([Notification::class => $older]);

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
                ->withQueryParams(['page' => ['offset' => 20]])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);

        // 26 entries in all: one per seeded discussion, plus the one from setUp().
        $this->assertEquals(['119', '120', '121', '122', '123', '124'], array_column($body['data'], 'id'));
    }

    #[Test]
    public function read_and_unread_notifications_are_listed_together()
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 2, 'title' => 'Bar', 'comment_count' => 1, 'user_id' => 2],
            ],
            Notification::class => [
                ['id' => 2, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'discussionRenamed', 'subject_id' => 2, 'read_at' => Carbon::now(), 'created_at' => Carbon::now()->subMinute()],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(['1', '2'], array_column($body['data'], 'id'));
        $this->assertEquals([false, true], array_column(array_column($body['data'], 'attributes'), 'isRead'));
    }

    #[Test]
    public function notifications_on_subjects_the_user_cannot_see_do_not_shorten_a_page()
    {
        $this->seedRenamedDiscussionNotifications(25);

        // Newer than every visible one, so the page has to look past all of them.
        $hidden = [];
        $notifications = [];

        for ($i = 0; $i < 30; $i++) {
            $hidden[] = ['id' => 200 + $i, 'title' => 'H'.$i, 'comment_count' => 1, 'user_id' => 1, 'hidden_at' => Carbon::now()];
            $notifications[] = ['id' => 200 + $i, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'discussionRenamed', 'subject_id' => 200 + $i, 'read_at' => null, 'created_at' => Carbon::now()->addMinutes($i + 1)];
        }

        $this->prepareDatabase([Discussion::class => $hidden, Notification::class => $notifications]);

        [$body] = $this->listNotifications(['total' => 0]);

        $this->assertEquals(array_merge(['1'], array_map('strval', range(100, 118))), array_column($body['data'], 'id'));
        $this->assertArrayHasKey('next', $body['links']);

        [$body] = $this->listNotifications(['offset' => 20, 'total' => 0]);

        $this->assertEquals(array_map('strval', range(119, 124)), array_column($body['data'], 'id'));
        $this->assertArrayNotHasKey('next', $body['links']);
    }

    #[Test]
    public function pages_match_the_grouped_notification_query_when_it_takes_over_from_the_batches()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addSearcher(Notification::class, ShortScanNotificationSearcher::class)
        );

        $this->assertTrue($this->assertPagesMatchTheGroupedQuery(true), 'No page fell back to the grouped query.');
    }

    #[Test]
    public function an_unread_notification_is_listed_rather_than_a_newer_read_one_about_the_same_subject()
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 10, 'title' => 'A', 'comment_count' => 1, 'user_id' => 2],
                ['id' => 11, 'title' => 'B', 'comment_count' => 1, 'user_id' => 2],
            ],
            Notification::class => array_map(fn (array $row): array => array_combine(['id', 'subject_id', 'read_at'], $row) + [
                'user_id' => 2, 'type' => 'discussionRenamed', 'created_at' => Carbon::now()->subDay()->addMinutes($row[0]),
            ], [
                [20, 10, null], [21, 10, null], [22, 10, Carbon::now()],
                [30, 11, Carbon::now()], [31, 11, Carbon::now()],
            ]),
        ]);

        [$body, $grouped] = $this->listNotifications(['total' => 0]);
        $this->assertSame([], $grouped);

        $ids = array_column($body['data'], 'id');
        $this->assertSame(['31', '21'], array_values(array_intersect($ids, ['20', '21', '22', '30', '31'])));

        $expected = $this->app()->getContainer()->make(NotificationRepository::class)->query(User::query()->findOrFail(2))->pluck('id');
        $this->assertSame($expected->map(strval(...))->all(), $ids);
    }

    #[Test]
    public function pages_match_the_grouped_notification_query()
    {
        $this->assertPagesMatchTheGroupedQuery(false);
    }

    /**
     * @return bool Whether the grouped query listed a page asked for without a total.
     */
    protected function assertPagesMatchTheGroupedQuery(bool $groupedWithoutTotal): bool
    {
        $fellBack = false;

        $this->extend(
            (new Extend\Notification())->type(PostSubjectBlueprint::class, ['alert'])
        );

        $this->seedMixedNotifications();

        $container = $this->app()->getContainer();
        $user = User::query()->findOrFail(2);
        $expected = $container->make(NotificationRepository::class)
            ->query($user)
            ->orderBy('notifications.id', 'desc')
            ->get()
            ->map(fn (Notification $notification): array => [(string) $notification->id, (int) $notification->unread_count])
            ->all();

        $this->assertCount(9, $expected);

        foreach ([true, false] as $withTotal) {
            foreach ([1, 3, 7, 9] as $limit) {
                $actual = [];

                for ($offset = 0; $offset < count($expected) + $limit; $offset += $limit) {
                    [$body, $grouped] = $this->listNotifications(['offset' => $offset, 'limit' => $limit] + ($withTotal ? [] : ['total' => 0]));

                    $actual = array_merge($actual, array_column($body['data'], 'id'));

                    $this->assertSame(
                        $offset + $limit < count($expected),
                        isset($body['links']['next']),
                        "links.next at offset $offset, limit $limit"
                    );

                    if ($withTotal) {
                        $this->assertSame(count($expected), $body['meta']['page']['total'] ?? null);
                        $this->assertNotEmpty($grouped, 'The grouped count query is no longer recognised.');
                    } else {
                        $this->assertArrayNotHasKey('total', $body['meta']['page']);

                        if (! $groupedWithoutTotal) {
                            $this->assertSame([], $grouped, 'The grouped query ran although no total was asked for.');
                        }

                        $fellBack = $fellBack || $grouped;
                    }
                }

                $this->assertSame(array_column($expected, 0), $actual, "limit $limit");
            }
        }

        $results = $container->make(SearchManager::class)
            ->query(Notification::class, new SearchCriteria($user, [], 100))
            ->getResults();

        $this->assertSame($expected, $results->map(fn (Notification $notification): array => [(string) $notification->id, (int) $notification->unread_count])->all());

        return $fellBack;
    }

    public static function queriesTheBatchesDoNotStandFor(): array
    {
        return [['a top-level OR'], ['another order'], ['a union']];
    }

    #[Test]
    #[DataProvider('queriesTheBatchesDoNotStandFor')]
    public function a_mutated_query_is_listed_by_the_grouped_query(string $mutation)
    {
        $mutator = match ($mutation) {
            'a top-level OR' => fn (DatabaseSearchState $search) => $search->getQuery()->orWhere('notifications.user_id', 3),
            'another order' => fn (DatabaseSearchState $search) => $search->getQuery()->reorder('notifications.id', 'asc'),
            'a union' => fn (DatabaseSearchState $search) => $search->getQuery()->unionAll(Notification::query()->select('notifications.*')->selectRaw('0 as unread_count')->whereRaw('1 = 0')),
        };

        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addMutator(NotificationSearcher::class, $mutator)
        );

        $this->seedMixedNotifications();

        [, $grouped] = $this->listNotifications(['total' => 0]);

        $this->assertNotEmpty($grouped);
    }

    #[Test]
    public function a_searcher_with_its_own_query_is_listed_by_it()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addSearcher(Notification::class, OwnQueryNotificationSearcher::class)
        );

        $this->seedMixedNotifications();

        [$body] = $this->listNotifications(['total' => 0]);

        $this->assertSame(['22'], array_column($body['data'], 'id'));
    }

    #[Test]
    public function a_page_keeps_what_a_search_mutator_selects()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addMutator(NotificationSearcher::class, function (DatabaseSearchState $search): void {
                    $search->getQuery()->addSelect(new Expression("'mutated' as marker"));
                })
        );

        $container = $this->app()->getContainer();

        $results = $container->make(SearchManager::class)
            ->query(Notification::class, new SearchCriteria(User::query()->findOrFail(2), [], 20))
            ->getResults();

        $this->assertSame(['mutated'], $results->pluck('marker')->all());
    }

    #[Test]
    public function the_largest_offset_gives_an_empty_page()
    {
        [$body] = $this->listNotifications(['offset' => PHP_INT_MAX, 'total' => 0]);

        $this->assertSame([], $body['data']);
    }

    /**
     * List user 2's notifications, and the queries that ran query()'s grouping.
     */
    protected function listNotifications(array $page): array
    {
        $db = $this->database();
        $db->enableQueryLog();

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => 2])
                ->withQueryParams(['page' => $page])
        );

        $queries = array_column($db->getQueryLog(), 'query');
        $db->flushQueryLog();

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $grouped = array_values(array_filter($queries, fn (string $sql): bool => stripos($sql, 'group by') !== false));

        return [json_decode((string) $response->getBody(), true), $grouped];
    }

    protected function seedMixedNotifications(): void
    {
        $now = Carbon::parse('2026-01-01 12:00:00');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 10, 'title' => 'A', 'comment_count' => 1, 'user_id' => 2],
                ['id' => 11, 'title' => 'B', 'comment_count' => 1, 'user_id' => 2],
                ['id' => 12, 'title' => 'C', 'comment_count' => 1, 'user_id' => 2],
                ['id' => 13, 'title' => 'Hidden', 'comment_count' => 1, 'user_id' => 1, 'hidden_at' => $now],
                ['id' => 14, 'title' => 'D', 'comment_count' => 1, 'user_id' => 2],
                ['id' => 15, 'title' => 'E', 'comment_count' => 1, 'user_id' => 2],
            ],
            Post::class => [
                ['id' => 10, 'discussion_id' => 10, 'user_id' => 2, 'type' => 'comment', 'content' => 'A', 'number' => 1],
                ['id' => 11, 'discussion_id' => 13, 'user_id' => 1, 'type' => 'comment', 'content' => 'B', 'number' => 1],
                ['id' => 12, 'discussion_id' => 11, 'user_id' => 2, 'type' => 'comment', 'content' => 'C', 'number' => 1, 'hidden_at' => $now],
                ['id' => 13, 'discussion_id' => 12, 'user_id' => 1, 'type' => 'comment', 'content' => 'D', 'number' => 1],
            ],
            Notification::class => [
                // Three on discussion 10: the newest unread row by id is the older date.
                ['id' => 20, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 10, 'read_at' => $now, 'created_at' => $now->copy()->subHours(5)],
                ['id' => 21, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 10, 'read_at' => null, 'created_at' => $now->copy()->subHours(1)],
                ['id' => 22, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 10, 'read_at' => null, 'created_at' => $now->copy()->subHours(3)],
                // The newest on discussion 11 is deleted, so the older one stands.
                ['id' => 23, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 11, 'read_at' => $now, 'created_at' => $now->copy()->subHours(2)],
                ['id' => 24, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 11, 'read_at' => null, 'created_at' => $now, 'is_deleted' => true],
                // Not visible: a hidden discussion, a post in it, a post that doesn't exist.
                ['id' => 25, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 13, 'read_at' => null, 'created_at' => $now],
                ['id' => 26, 'user_id' => 2, 'type' => 'postSubjectBlueprint', 'subject_id' => 11, 'read_at' => null, 'created_at' => $now],
                ['id' => 27, 'user_id' => 2, 'type' => 'postSubjectBlueprint', 'subject_id' => 99, 'read_at' => null, 'created_at' => $now],
                // Same subject id, another type: a group of its own.
                ['id' => 28, 'user_id' => 2, 'type' => 'postSubjectBlueprint', 'subject_id' => 10, 'read_at' => null, 'created_at' => $now->copy()->subHours(4)],
                ['id' => 29, 'user_id' => 2, 'type' => 'postSubjectBlueprint', 'subject_id' => 10, 'read_at' => $now, 'created_at' => $now->copy()->subHours(4)],
                ['id' => 30, 'user_id' => 2, 'type' => 'postSubjectBlueprint', 'subject_id' => 13, 'read_at' => null, 'created_at' => $now->copy()->subHours(6)],
                // A hidden post of the user's own, which they still see; and a type that isn't registered.
                ['id' => 31, 'user_id' => 2, 'type' => 'postSubjectBlueprint', 'subject_id' => 12, 'read_at' => null, 'created_at' => $now->copy()->subMinutes(30)],
                ['id' => 37, 'user_id' => 2, 'type' => 'postLiked', 'subject_id' => 10, 'read_at' => null, 'created_at' => $now->copy()->addHour()],
                // Ties on the date, in both id orders.
                ['id' => 32, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 12, 'read_at' => null, 'created_at' => $now->copy()->subHours(4)],
                ['id' => 33, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 14, 'read_at' => null, 'created_at' => $now->copy()->subHours(4)],
                ['id' => 34, 'user_id' => 2, 'type' => 'discussionRenamed', 'subject_id' => 15, 'read_at' => $now, 'created_at' => $now->copy()->subHours(7)],
                ['id' => 35, 'user_id' => 3, 'type' => 'discussionRenamed', 'subject_id' => 10, 'read_at' => null, 'created_at' => $now->copy()->addHour()],
                ['id' => 36, 'user_id' => 3, 'type' => 'discussionRenamed', 'subject_id' => 15, 'read_at' => null, 'created_at' => $now->copy()->addHour()],
            ],
        ]);
    }

    /**
     * Give user 2 one `discussionRenamed` notification on each of $count new
     * discussions, the newest on the lowest discussion id.
     */
    protected function seedRenamedDiscussionNotifications(int $count): void
    {
        $discussions = [];
        $notifications = [];

        for ($i = 0; $i < $count; $i++) {
            $id = 100 + $i;
            $discussions[] = ['id' => $id, 'title' => 'D'.$id, 'comment_count' => 1, 'user_id' => 2];
            $notifications[] = ['id' => $id, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'discussionRenamed', 'subject_id' => $id, 'read_at' => null, 'created_at' => Carbon::now()->subMinutes($i + 1)];
        }

        $this->prepareDatabase([
            Discussion::class => $discussions,
            Notification::class => $notifications,
        ]);
    }
}

class ShortScanNotificationSearcher extends NotificationSearcher
{
    protected const MAX_BATCH = 2;
    protected const SCAN_LIMIT = 6;
}

class OwnQueryNotificationSearcher extends NotificationSearcher
{
    public function getQuery(User $actor): Builder
    {
        return parent::getQuery($actor)->where('notifications.subject_id', 10)->where('notifications.type', 'discussionRenamed');
    }
}

class UserSubjectBlueprint implements BlueprintInterface, AlertableInterface
{
    public function getFromUser(): ?User
    {
        return null;
    }

    public function getSubject(): ?AbstractModel
    {
        return null;
    }

    public function getData(): mixed
    {
        return [];
    }

    public static function getType(): string
    {
        return 'userSubjectBlueprint';
    }

    public static function getSubjectModel(): string
    {
        return User::class;
    }
}

class PostSubjectBlueprint implements BlueprintInterface, AlertableInterface
{
    public function getFromUser(): ?User
    {
        return null;
    }

    public function getSubject(): ?AbstractModel
    {
        return null;
    }

    public function getData(): mixed
    {
        return [];
    }

    public static function getType(): string
    {
        return 'postSubjectBlueprint';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }
}
