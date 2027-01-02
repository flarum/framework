<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialogs;

use Carbon\Carbon;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Permission fields on the conversations' last messages read each
 * conversation's members, which the list has already loaded.
 */
class ListQueriesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages', 'flarum-likes');

        $now = Carbon::now();
        $users = [['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1]];
        $dialogs = $messages = $members = [];

        // Enough conversations that a query per conversation clears the
        // repeated-query threshold. The last word is always the other member's.
        foreach (range(10, 16) as $id) {
            $users[] = ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1];
            $dialogs[] = ['id' => $id, 'type' => 'direct', 'first_message_id' => $id, 'last_message_id' => $id, 'last_message_at' => $now->copy()->subMinutes($id)];
            $messages[] = ['id' => $id, 'dialog_id' => $id, 'user_id' => $id, 'content' => '<t><p>Hi Alice</p></t>', 'number' => 1, 'created_at' => $now->copy()->subMinutes($id)];
            $members[] = ['dialog_id' => $id, 'user_id' => 3, 'joined_at' => $now];
            $members[] = ['dialog_id' => $id, 'user_id' => $id, 'joined_at' => $now];
        }

        $this->prepareDatabase([
            User::class => $users,
            Dialog::class => $dialogs,
            DialogMessage::class => $messages,
            'dialog_user' => $members,
        ]);
    }

    /** What the messages page and the deck ask for. */
    public static function includes(): array
    {
        return [
            'messages page' => ['lastMessage.user,lastMessage.eventUsers,lastMessage.eventGroups,users.groups,groups'],
            'deck' => ['lastMessage,lastMessage.user,lastMessage.eventUsers,lastMessage.eventGroups'],
        ];
    }

    #[Test]
    #[DataProvider('includes')]
    public function listing_conversations_with_their_last_messages_does_not_look_up_each_conversation_again(string $include): void
    {
        $db = $this->database();
        $db->enableQueryLog();

        $response = $this->send(
            $this->request('GET', '/api/dialogs', ['authenticatedAs' => 3])
                ->withQueryParams(['include' => $include])
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);
        $this->assertCount(7, $body['data']);

        foreach ($body['data'] as $dialog) {
            $this->assertTrue($dialog['attributes']['canSendMessage']);
        }

        $lastMessages = array_filter($body['included'], fn (array $item): bool => $item['type'] === 'dialog-messages');
        $this->assertCount(7, $lastMessages);

        foreach ($lastMessages as $message) {
            $this->assertTrue($message['attributes']['canLike'], 'Alice may like what was said to her.');
        }

        $queries = array_map(fn (array $query) => str_replace(['`', '"'], '"', $query['query']), $db->getQueryLog());

        $this->assertEmpty(
            array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "dialogs" where "dialogs"."id" = ?')),
            'Each last message reads the dialog it was listed under.'
        );

        $this->assertVisibilityNotCheckedAgain($queries);

        // Alice's own groups are looked up once; everyone else's with the page.
        $this->assertLessThanOrEqual(
            1,
            count(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "groups" inner join "group_user"') && str_contains($sql, '"group_user"."user_id" = ?'))),
            'The authors of the last messages come with their groups.'
        );
    }

    #[Test]
    public function listing_groups_does_not_check_again_that_each_is_the_members(): void
    {
        $this->setting('flarum-messages.allow_group_names', '1');

        $db = $this->database();
        $db->table('dialogs')->update(['type' => Dialog::GROUP, 'user_id' => 3]);
        $db->enableQueryLog();

        $response = $this->send($this->request('GET', '/api/dialogs', ['authenticatedAs' => 3]));
        $body = json_decode((string) $response->getBody(), true);

        $this->assertCount(7, $body['data']);

        foreach ($body['data'] as $dialog) {
            foreach (['canRename', 'canAddMembers', 'canRemoveMembers', 'canSendMessage'] as $flag) {
                $this->assertTrue($dialog['attributes'][$flag], $flag);
            }
        }

        $this->assertVisibilityNotCheckedAgain(array_column($db->getQueryLog(), 'query'));
    }

    /** @param string[] $queries */
    protected function assertVisibilityNotCheckedAgain(array $queries): void
    {
        $this->assertEmpty(
            // The table prefix, if there is one, is part of the alias.
            array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select exists(') && str_contains($sql, 'dialog_audience')),
            'What the member may do in each conversation is decided without checking again that it is theirs.'
        );
    }
}
