<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\access_tokens;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RepeatedQueryDetector;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The admin access tokens page lists `/api/access-tokens?include=user`, filters by user and type
 * and sorts by the dates.
 */
class ListWithUserTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int HIDDEN_GROUP = 10;
    private const int TOKEN_MODERATORS = 11;
    private const int OWNER_COUNT = 12;

    protected function setUp(): void
    {
        parent::setUp();

        $time = Carbon::parse('2024-01-01 00:00:00');
        $users = [
            $this->normalUser(),
            ['id' => 3, 'username' => 'owner', 'email' => 'owner@private.local', 'is_email_confirmed' => 0],
            ['id' => 5, 'username' => 'tokenmod', 'email' => 'tm@machine.local', 'is_email_confirmed' => 1],
        ];
        $tokens = [
            ['id' => 100, 'token' => 'ownersessiontokenvalue00000000000000000', 'user_id' => 3, 'type' => 'session', 'last_activity_at' => $time, 'created_at' => $time, 'last_ip_address' => '10.0.0.3'],
            ['id' => 101, 'token' => 'ownerdevelopertokenvalue000000000000000', 'user_id' => 3, 'type' => 'developer', 'title' => 'owner dev', 'last_activity_at' => $time, 'created_at' => $time],
            ['id' => 103, 'token' => 'normaldevelopertokenvalue00000000000000', 'user_id' => 2, 'type' => 'developer', 'title' => 'own dev', 'last_activity_at' => $time, 'created_at' => $time],
        ];

        for ($i = 0; $i < self::OWNER_COUNT; $i++) {
            $userId = 20 + $i;
            $users[] = ['id' => $userId, 'username' => 'owner'.$userId, 'email' => 'owner'.$userId.'@machine.local', 'is_email_confirmed' => 1];
            $tokens[] = ['id' => 200 + $i, 'token' => 'token'.$userId, 'user_id' => $userId, 'type' => 'developer', 'last_activity_at' => $time, 'created_at' => $time->copy()->subDay()];
        }

        $this->prepareDatabase([
            User::class => $users,
            AccessToken::class => $tokens,
            Group::class => [
                ['id' => self::HIDDEN_GROUP, 'name_singular' => 'Hidden', 'name_plural' => 'Hiddens', 'is_hidden' => 1],
                ['id' => self::TOKEN_MODERATORS, 'name_singular' => 'TokenMod', 'name_plural' => 'TokenMods', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => self::HIDDEN_GROUP],
                ['user_id' => 5, 'group_id' => self::TOKEN_MODERATORS],
            ],
            'group_permission' => [
                ['permission' => 'moderateAccessTokens', 'group_id' => self::TOKEN_MODERATORS],
            ],
        ]);
    }

    /**
     * @return array{int, array<string, mixed>, string}
     */
    private function list(int $actor, array $query): array
    {
        $response = $this->send(
            $this->request('GET', '/api/access-tokens', ['authenticatedAs' => $actor])->withQueryParams($query + ['page' => ['limit' => 50]])
        );
        $raw = (string) $response->getBody();

        return [$response->getStatusCode(), json_decode($raw, true), $raw];
    }

    #[Test]
    public function a_member_only_ever_gets_their_own_tokens_and_themselves()
    {
        $queries = [
            [],
            ['filter' => ['user' => '3']],
            ['filter' => ['-user' => '2']],
            ['filter' => ['type' => 'session']],
            ['filter' => ['-type' => 'developer']],
            ['include' => 'user'],
            ['include' => 'user.groups'],
            ['sort' => '-lastActivityAt'],
        ];

        foreach ($queries as $query) {
            [$status, $body, $raw] = $this->list(2, $query);

            $this->assertSame(200, $status, $raw);

            foreach ($body['data'] as $token) {
                $this->assertSame(2, (int) $token['attributes']['userId'], $raw);
            }

            foreach ($body['included'] ?? [] as $included) {
                $this->assertFalse($included['type'] === 'users' && (int) $included['id'] !== 2, $raw);
            }

            $this->assertStringNotContainsString('owner', $raw);
            $this->assertStringNotContainsString('10.0.0.', $raw);
        }
    }

    #[Test]
    public function included_owners_carry_only_what_the_actor_may_see()
    {
        [$status, $body, $raw] = $this->list(5, ['include' => 'user.groups']);

        $this->assertSame(200, $status, $raw);
        $this->assertGreaterThanOrEqual(3 + self::OWNER_COUNT, count($body['data']));

        foreach ($body['included'] as $included) {
            if ($included['type'] === 'users' && (int) $included['id'] !== 5) {
                $this->assertArrayNotHasKey('email', $included['attributes'], $raw);
                $this->assertArrayNotHasKey('isEmailConfirmed', $included['attributes'], $raw);
            }

            $this->assertFalse($included['type'] === 'groups' && (int) $included['id'] === self::HIDDEN_GROUP, $raw);
        }

        foreach (['ownersessiontokenvalue', 'ownerdevelopertokenvalue', 'normaldevelopertokenvalue'] as $token) {
            $this->assertStringNotContainsString($token, $raw);
        }
    }

    #[Test]
    #[DataProvider('includes')]
    public function a_policy_decides_on_owners_the_actor_cannot_see(array $query)
    {
        $this->extend(
            (new Extend\Policy())->modelPolicy(User::class, ProtectedOwnerPolicy::class),
            (new Extend\ModelVisibility(User::class))->scope(
                fn (User $actor, Builder $query) => $query->whereKeyNot(ProtectedOwnerPolicy::OWNER)
            )
        );

        [$status, $body, $raw] = $this->list(5, $query);

        $this->assertSame(200, $status, $raw);

        $canDelete = array_column(array_column($body['data'], 'attributes'), 'canDelete', 'userId');

        $this->assertFalse($canDelete[ProtectedOwnerPolicy::OWNER]);
        $this->assertTrue($canDelete[20]);

        $owners = array_column(array_filter($body['included'] ?? [], fn (array $r) => $r['type'] === 'users'), 'id');

        $this->assertNotContains((string) ProtectedOwnerPolicy::OWNER, $owners);
        $this->assertSame(isset($query['include']), in_array('20', $owners, true));
    }

    public static function includes(): iterable
    {
        yield 'without owners' => [[]];
        yield 'with owners' => [['include' => 'user']];
    }

    public static function listings(): iterable
    {
        yield 'admin' => [1, []];
        yield 'admin, with owners' => [1, ['include' => 'user']];
        yield 'token moderator' => [5, []];
        yield 'token moderator, with owners' => [5, ['include' => 'user']];
    }

    #[Test]
    #[DataProvider('listings')]
    public function the_query_count_does_not_grow_with_the_tokens(int $actor, array $query)
    {
        // The first request also fills caches that later ones read.
        $this->queriesFor($actor, $query, 2);

        $few = $this->queriesFor($actor, $query, 2);
        $many = $this->queriesFor($actor, $query, self::OWNER_COUNT);

        $this->assertSame(count($few), count($many), "These queries grew with the tokens:\n".$this->describeGrowth($few, $many));
    }

    private function queriesFor(int $actor, array $query, int $limit): array
    {
        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        // The oldest tokens each have an owner of their own.
        [$status, $body, $raw] = $this->list($actor, $query + ['sort' => 'createdAt', 'page' => ['limit' => $limit]]);

        $queries = $db->getQueryLog();
        $db->disableQueryLog();

        $this->assertSame(200, $status, $raw);
        $this->assertCount($limit, $body['data']);
        $this->assertCount($limit, array_unique(array_column(array_column($body['data'], 'attributes'), 'userId')));

        return $queries;
    }

    private function describeGrowth(array $few, array $many): string
    {
        $shapes = fn (array $queries) => array_count_values(array_map(
            fn (array $query) => RepeatedQueryDetector::normalise($query['query']),
            $queries
        ));

        $before = $shapes($few);
        $lines = [];

        foreach ($shapes($many) as $shape => $count) {
            if ($count !== ($before[$shape] ?? 0)) {
                $lines[] = sprintf('  %d -> %d: %s', $before[$shape] ?? 0, $count, $shape);
            }
        }

        return implode("\n", $lines);
    }

    #[Test]
    public function only_the_dates_are_sortable()
    {
        foreach (['createdAt', '-lastActivityAt'] as $sort) {
            $this->assertSame(200, $this->list(1, ['sort' => $sort])[0], $sort);
        }

        foreach (['token', 'lastIpAddress', 'last_user_agent', 'userId', 'type'] as $sort) {
            $this->assertSame(400, $this->list(2, ['sort' => $sort])[0], $sort);
        }
    }
}

class ProtectedOwnerPolicy extends AbstractPolicy
{
    public const int OWNER = 3;

    public function moderateAccessTokens(User $actor, User $user): ?string
    {
        return $user->id === self::OWNER ? $this->deny() : null;
    }
}
