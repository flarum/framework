<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_messages;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * A message's author comes with their groups, which the stream shows as
 * badges. Someone in a conversation only through one of its recipient groups
 * isn't among its addressed members, so nothing else loads their groups.
 */
class AuthorGroupsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $now = Carbon::now();

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Helper', 'name_plural' => 'Helpers', 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'Secret', 'name_plural' => 'Secrets', 'is_hidden' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 10],
                ['user_id' => 3, 'group_id' => 11],
                ['user_id' => 4, 'group_id' => 10],
            ],
            // Written to the Helpers. Alice replied, which gave her a row, but
            // not as an addressed member.
            Dialog::class => [
                ['id' => 90, 'type' => 'group', 'first_message_id' => 90, 'last_message_id' => 91, 'last_message_at' => $now],
            ],
            DialogMessage::class => [
                ['id' => 90, 'dialog_id' => 90, 'user_id' => 1, 'content' => '<t><p>Hi Helpers</p></t>', 'number' => 1, 'created_at' => $now],
                ['id' => 91, 'dialog_id' => 90, 'user_id' => 3, 'content' => '<t><p>Hi</p></t>', 'number' => 2, 'created_at' => $now],
            ],
            'dialog_user' => [
                ['dialog_id' => 90, 'user_id' => 1, 'joined_at' => $now, 'last_read_message_id' => 90],
                ['dialog_id' => 90, 'user_id' => 3, 'joined_at' => $now, 'last_read_message_id' => 91, 'is_recipient' => false],
            ],
            'dialog_group' => [
                ['dialog_id' => 90, 'group_id' => 10],
            ],
        ]);
    }

    /** @return array{0: array, 1: array} The response's data and what it included. */
    private function get(string $path, int $as, array $query = []): array
    {
        $response = $this->send($this->request('GET', $path, ['authenticatedAs' => $as])->withQueryParams($query));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);

        return [$body['data'], $body['included'] ?? []];
    }

    /** @return string[] The ids of the groups the payload gives the user. */
    private function groupsOf(array $included, string $userId): array
    {
        $user = collect($included)->first(fn (array $item): bool => $item['type'] === 'users' && $item['id'] === $userId);
        $this->assertNotNull($user, "User $userId is not included.");

        $ids = array_column($user['relationships']['groups']['data'] ?? [], 'id');

        foreach ($ids as $id) {
            $this->assertTrue(
                collect($included)->contains(fn (array $item): bool => $item['type'] === 'groups' && $item['id'] === $id),
                "Group $id is linked but not included."
            );
        }

        return $ids;
    }

    #[Test]
    public function the_stream_gives_an_author_who_is_in_only_through_a_group_their_groups(): void
    {
        [, $included] = $this->get('/api/dialog-messages', 4, ['filter' => ['dialog' => '90']]);

        $this->assertSame(['10'], $this->groupsOf($included, '3'));
        $this->assertSame(['1'], $this->groupsOf($included, '1'));
    }

    #[Test]
    public function a_single_message_gives_its_author_their_groups(): void
    {
        [, $included] = $this->get('/api/dialog-messages/91', 4);

        $this->assertSame(['10'], $this->groupsOf($included, '3'));
    }

    #[Test]
    public function hidden_groups_go_only_to_those_who_may_see_them(): void
    {
        [, $included] = $this->get('/api/dialog-messages', 1, ['filter' => ['dialog' => '90']]);

        $ids = $this->groupsOf($included, '3');
        sort($ids);
        $this->assertSame(['10', '11'], $ids);
    }

    /** Distinct authors, enough for the test case's repeated-query detector to fail an N+1. */
    #[Test]
    public function a_page_of_many_authors_loads_their_groups_at_once(): void
    {
        $now = Carbon::now();
        $users = $memberships = $messages = [];

        foreach (range(20, 34) as $number => $userId) {
            $users[] = ['id' => $userId, 'username' => "user$userId", 'email' => "user$userId@machine.local", 'is_email_confirmed' => 1];
            $memberships[] = ['user_id' => $userId, 'group_id' => 10];
            $messages[] = ['id' => 100 + $number, 'dialog_id' => 90, 'user_id' => $userId, 'content' => '<t><p>Hi</p></t>', 'number' => 3 + $number, 'created_at' => $now];
        }

        $this->prepareDatabase([User::class => $users, 'group_user' => $memberships, DialogMessage::class => $messages]);

        [$data, $included] = $this->get('/api/dialog-messages', 4, ['filter' => ['dialog' => '90']]);

        $this->assertCount(17, $data);
        $this->assertSame(['10'], $this->groupsOf($included, '34'));
    }
}
