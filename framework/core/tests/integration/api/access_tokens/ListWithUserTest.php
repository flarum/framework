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
use Flarum\Testing\integration\TestCase;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ListWithUserTest extends TestCase
{
    private const int HIDDEN_GROUP = 10;
    private const int MODERATOR = 2;
    private const int OWNER_COUNT = 12;

    protected function setUp(): void
    {
        parent::setUp();

        $owners = range(3, 2 + self::OWNER_COUNT);
        $time = Carbon::parse('2024-01-01');

        $this->prepareDatabase([
            User::class => array_map(
                fn (int $id) => ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1],
                [self::MODERATOR, ...$owners]
            ),
            AccessToken::class => array_map(
                fn (int $id) => ['id' => $id, 'token' => "token$id", 'user_id' => $id, 'type' => 'developer', 'last_activity_at' => $time, 'created_at' => $time],
                $owners
            ),
            Group::class => [
                ['id' => self::HIDDEN_GROUP, 'name_singular' => 'Hidden', 'name_plural' => 'Hiddens', 'is_hidden' => 1],
            ],
            'group_user' => [
                ['user_id' => ProtectedOwnerPolicy::OWNER, 'group_id' => self::HIDDEN_GROUP],
                ['user_id' => self::MODERATOR, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['permission' => 'moderateAccessTokens', 'group_id' => Group::MODERATOR_ID],
            ],
        ]);
    }

    private function list(int $actor, array $query): array
    {
        $response = $this->send(
            $this->request('GET', '/api/access-tokens', ['authenticatedAs' => $actor])->withQueryParams($query)
        );

        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }

    /** @return array<int, array<string, mixed>> attributes by id */
    private function included(array $body, string $type): array
    {
        return array_column(array_filter($body['included'], fn (array $resource) => $resource['type'] === $type), 'attributes', 'id');
    }

    #[Test]
    public function a_moderator_sees_no_emails_or_hidden_groups_of_the_owners()
    {
        $body = $this->list(self::MODERATOR, ['include' => 'user.groups']);

        $this->assertArrayNotHasKey('email', $this->included($body, 'users')[ProtectedOwnerPolicy::OWNER]);
        $this->assertSame([Group::MODERATOR_ID], array_keys($this->included($body, 'groups')));
    }

    #[Test]
    public function a_policy_decides_on_owners_the_actor_cannot_see()
    {
        $this->extend(
            (new Extend\Policy())->modelPolicy(User::class, ProtectedOwnerPolicy::class),
            (new Extend\ModelVisibility(User::class))->scope(
                fn (User $actor, Builder $query) => $query->whereKeyNot(ProtectedOwnerPolicy::OWNER)
            )
        );

        $body = $this->list(self::MODERATOR, ['include' => 'user']);
        $canDelete = array_column(array_column($body['data'], 'attributes'), 'canDelete', 'userId');

        $this->assertFalse($canDelete[ProtectedOwnerPolicy::OWNER]);
        $this->assertTrue($canDelete[4]);

        $response = $this->send(
            $this->request('DELETE', '/api/access-tokens/'.ProtectedOwnerPolicy::OWNER, ['authenticatedAs' => self::MODERATOR])
        );
        $this->assertSame(404, $response->getStatusCode());

        $this->assertArrayNotHasKey(ProtectedOwnerPolicy::OWNER, $this->included($body, 'users'));
        $this->assertArrayHasKey(4, $this->included($body, 'users'));
    }

    public static function listings(): array
    {
        return [
            'moderator' => [self::MODERATOR, []],
            'admin, with owners' => [1, ['include' => 'user']],
        ];
    }

    #[Test]
    #[DataProvider('listings')]
    public function the_query_count_does_not_grow_with_the_tokens(int $actor, array $query)
    {
        // The first request also fills caches that later ones read.
        $this->countQueries($actor, $query, 2);

        $this->assertSame(
            $this->countQueries($actor, $query, 2),
            $this->countQueries($actor, $query, self::OWNER_COUNT)
        );
    }

    private function countQueries(int $actor, array $query, int $limit): int
    {
        $database = $this->database();
        $database->flushQueryLog();
        $database->enableQueryLog();

        // The oldest tokens each have an owner of their own.
        $body = $this->list($actor, $query + ['sort' => 'createdAt', 'page' => ['limit' => $limit]]);

        $this->assertCount($limit, $body['data']);

        return count($database->getQueryLog());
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
