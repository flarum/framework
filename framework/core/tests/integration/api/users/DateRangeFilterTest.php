<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class DateRangeFilterTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int MEMBER = 2;
    private const int MODERATOR = 6;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'early', 'email' => 'early@machine.local', 'joined_at' => '2024-01-10 08:00:00', 'last_seen_at' => '2024-06-01 12:00:00', 'preferences' => json_encode(['discloseOnline' => false])],
                ['id' => 4, 'username' => 'middle', 'email' => 'middle@machine.local', 'joined_at' => '2024-03-15 23:30:00', 'last_seen_at' => '2025-01-01 00:00:00'],
                ['id' => 5, 'username' => 'late', 'email' => 'late@machine.local', 'joined_at' => '2024-06-30 00:00:00', 'last_seen_at' => null],
                ['id' => self::MODERATOR, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => self::MODERATOR, 'group_id' => Group::MODERATOR_ID],
            ],
        ]);
    }

    private function filter(string $key, string|array $value, int $actorId): ResponseInterface
    {
        return $this->send(
            $this->request('GET', '/api/users', ['authenticatedAs' => $actorId])->withQueryParams(['filter' => [$key => $value]])
        );
    }

    /** @param list<int> $expected those of the users 3 to 5 that the filter returns */
    private function assertFilters(array $expected, string $key, string $value, int $actorId): void
    {
        $body = json_decode((string) $this->filter($key, $value, $actorId)->getBody(), true);

        $this->assertSame($expected, array_values(array_intersect([3, 4, 5], array_column($body['data'], 'id'))));
    }

    public static function joinedAtRanges(): array
    {
        return [
            'a single day is a whole day' => ['2024-03-15', [4]],
            'from a day on' => ['2024-03-15..', [4, 5]],
            'up to and including a day' => ['..2024-06-29', [3, 4]],
        ];
    }

    #[Test]
    #[DataProvider('joinedAtRanges')]
    public function joined_at_filters_by_day_range(string $value, array $expected)
    {
        $this->assertFilters($expected, 'joinedAt', $value, self::MEMBER);
    }

    #[Test]
    public function a_malformed_range_is_a_validation_error()
    {
        foreach (['yesterday', ['2024-01-01', '..']] as $value) {
            $this->assertEquals(422, $this->filter('joinedAt', $value, self::MEMBER)->getStatusCode());
        }
    }

    #[Test]
    public function a_negated_range_includes_users_without_a_date()
    {
        $this->assertFilters([3], 'lastSeenAt', '2024-05-01..2024-12-31', self::MODERATOR);
        $this->assertFilters([4, 5], '-lastSeenAt', '2024-05-01..2024-12-31', self::MODERATOR);
    }

    #[Test]
    public function last_seen_at_is_ignored_without_the_permission()
    {
        // User 3 hides when they were last seen: ranges must not reveal it.
        foreach (['lastSeenAt', '-lastSeenAt'] as $key) {
            $this->assertFilters([3, 4, 5], $key, '2024-05-01..2024-12-31', self::MEMBER);
        }
    }
}
