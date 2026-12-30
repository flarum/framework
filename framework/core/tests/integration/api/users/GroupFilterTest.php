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
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class GroupFilterTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'agent', 'email' => 'agent@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Agent', 'name_plural' => 'Agents', 'is_hidden' => 1],
                ['id' => 11, 'name_singular' => 'Équipe', 'name_plural' => 'Équipeß ', 'is_hidden' => 0],
                ['id' => 12, 'name_singular' => '4', 'name_plural' => '4', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
                ['user_id' => 4, 'group_id' => 10],
                ['user_id' => 2, 'group_id' => 11],
                ['user_id' => 1, 'group_id' => 12],
            ],
            'group_permission' => [
                ['permission' => 'searchUsers', 'group_id' => Group::GUEST_ID],
            ],
        ]);
    }

    protected function filter(array $filter, ?int $actor = 1): array
    {
        $response = $this->send(
            $this->request('GET', '/api/users', $actor ? ['authenticatedAs' => $actor] : [])
                ->withQueryParams(['filter' => $filter])
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return Arr::pluck(json_decode($body, true)['data'], 'id');
    }

    public static function groupIdentifiers(): array
    {
        return [
            'id' => ['4'],
            'singular name' => ['mod'],
            'plural name' => ['mods'],
            'name in another case' => ['Mods'],
        ];
    }

    #[Test]
    #[DataProvider('groupIdentifiers')]
    public function shows_members_of_a_group(string $group)
    {
        $this->assertEquals(['3'], $this->filter(['group' => $group]));
    }

    public static function accentedNames(): array
    {
        return [
            'as stored' => ['Équipe'],
            'lowercase' => ['équipe'],
            'uppercase plural, ß as SS' => ['ÉQUIPESS'],
            'plural without the stored trailing space' => ['équipeß'],
        ];
    }

    #[Test]
    #[DataProvider('accentedNames')]
    public function matches_names_outside_ascii_in_any_case(string $group)
    {
        $this->assertEquals(['2'], $this->filter(['group' => $group]));
    }

    #[Test]
    public function shows_members_of_any_listed_group()
    {
        $this->assertEqualsCanonicalizing(['1', '3'], $this->filter(['group' => 'mods,admins']));
    }

    #[Test]
    public function negated_shows_users_outside_the_group()
    {
        $this->assertEqualsCanonicalizing(['1', '2', '4'], $this->filter(['-group' => 'mods']));
    }

    #[Test]
    public function members_group_means_every_user()
    {
        $this->assertEqualsCanonicalizing(['1', '2', '3', '4'], $this->filter(['group' => 'members']));
        $this->assertEquals([], $this->filter(['-group' => (string) Group::MEMBER_ID]));
    }

    #[Test]
    public function unknown_group_matches_nothing()
    {
        $this->assertEquals([], $this->filter(['group' => 'nobody']));
        $this->assertEquals([], $this->filter(['group' => 'guests']));
        $this->assertEqualsCanonicalizing(['1', '2', '3', '4'], $this->filter(['-group' => 'nobody']));
    }

    #[Test]
    public function ignores_spaces_around_identifiers()
    {
        $this->assertEqualsCanonicalizing(['1', '3'], $this->filter(['group' => 'mods, admins']));
        $this->assertEqualsCanonicalizing(['1', '3'], $this->filter(['group' => ' 4 ,1']));
    }

    public static function malformedIds(): array
    {
        return [
            'fraction' => ['3.5'],
            'exponent' => ['4e0'],
            'negative' => ['-4'],
        ];
    }

    #[Test]
    #[DataProvider('malformedIds')]
    public function malformed_id_matches_nothing(string $group)
    {
        $this->assertEquals([], $this->filter(['group' => $group]));
        $this->assertEqualsCanonicalizing(['1', '2', '3', '4'], $this->filter(['-group' => $group]));
    }

    #[Test]
    public function number_is_an_id_not_a_name()
    {
        $this->assertEquals(['3'], $this->filter(['group' => '4']));
    }

    #[Test]
    public function hidden_group_works_for_actors_who_can_see_it()
    {
        $this->assertEquals(['4'], $this->filter(['group' => 'agents']));
    }

    #[Test]
    public function hidden_group_does_not_reveal_its_members()
    {
        $this->assertEquals([], $this->filter(['group' => 'agents'], 2));
        $this->assertEquals([], $this->filter(['group' => '10'], null));
        $this->assertEqualsCanonicalizing(['1', '2', '3', '4'], $this->filter(['-group' => 'agents'], 2));
    }

    #[Test]
    public function does_not_send_member_ids_back_to_the_database()
    {
        $this->prepareDatabase([
            User::class => array_map(fn (int $id) => ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1], range(100, 199)),
            'group_user' => array_map(fn (int $id) => ['user_id' => $id, 'group_id' => Group::MODERATOR_ID], range(100, 199)),
        ]);

        $db = $this->database();
        $db->enableQueryLog();

        $this->filter(['group' => 'mods']);

        $mostBindings = max(array_map(fn (array $query): int => count($query['bindings']), $db->getQueryLog()));

        $this->assertLessThan(50, $mostBindings, 'The query grows with the size of the group.');
    }
}
