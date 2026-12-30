<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration;

use Carbon\Carbon;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class NumberingTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice'],
                ['id' => 4, 'username' => 'bob'],
            ],
            Dialog::class => [
                ['id' => 102, 'type' => 'direct', 'first_message_id' => 102, 'last_message_id' => 103],
            ],
            DialogMessage::class => [
                ['id' => 102, 'dialog_id' => 102, 'user_id' => 3, 'content' => 'One', 'number' => 1],
                ['id' => 103, 'dialog_id' => 102, 'user_id' => 1, 'content' => 'Four', 'number' => 4],
            ],
            'dialog_user' => [
                ['dialog_id' => 102, 'user_id' => 3, 'joined_at' => Carbon::now()],
                ['dialog_id' => 102, 'user_id' => 1, 'joined_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function a_new_conversation_does_not_wait_for_another_still_being_started(): void
    {
        $db = $this->connection();

        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'])) {
            $this->markTestSkipped('Only InnoDB locks the gaps between index entries.');
        }

        $other = $this->app()->getContainer()->make(ConnectionFactory::class)->make($db->getConfig(), 'other');
        $other->beginTransaction();

        try {
            $id = $other->table('dialogs')->insertGetId(['type' => 'direct', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $other->table('dialog_messages')->insert(['dialog_id' => $id, 'content' => '', 'number' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

            $db->statement('SET SESSION innodb_lock_wait_timeout = 1');

            $response = $this->sendMessage(['attributes' => ['content' => 'Hello', 'users' => [['id' => 4]]]]);
        } finally {
            $other->rollBack();
            $other->disconnect();
        }

        $this->assertNumbered(1, $response);
    }

    #[Test]
    public function a_message_locks_its_conversation_before_anything_else_is_read_in_the_transaction(): void
    {
        $db = $this->connection();

        if ($db->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite allows one writer at a time.');
        }

        $outside = $db->transactionLevel();
        $first = null;

        $db->listen(function (QueryExecuted $query) use ($db, $outside, &$first): void {
            if ($db->transactionLevel() > $outside) {
                $first ??= strtolower($query->sql);
            }
        });

        $response = $this->sendMessage([
            'attributes' => ['content' => 'Hello'],
            'relationships' => ['dialog' => ['data' => ['type' => 'dialogs', 'id' => '102']]],
        ]);

        $this->assertNumbered(5, $response);
        $this->assertMatchesRegularExpression('/from ["`]\w*dialogs["`] .*for update/', (string) $first);
    }

    #[Test]
    public function messages_are_numbered_in_order(): void
    {
        $this->app();

        $dialog = Dialog::query()->create(['type' => 'group', 'user_id' => 3]);
        $numbers = [];

        foreach (['One', 'Two', 'Three'] as $content) {
            $message = new DialogMessage();
            $message->dialog_id = $dialog->id;
            $message->user_id = 3;
            $message->parsed_content = $content;
            $message->save();

            $numbers[] = $message->refresh()->number;
        }

        $this->assertSame([1, 2, 3], $numbers);
    }

    private function connection(): Connection
    {
        $db = $this->database();
        $this->assertInstanceOf(Connection::class, $db);

        return $db;
    }

    private function sendMessage(array $data): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/dialog-messages', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'dialog-messages'] + $data],
        ]));
    }

    private function assertNumbered(int $number, ResponseInterface $response): void
    {
        $body = (string) $response->getBody();

        $this->assertEquals(201, $response->getStatusCode(), $body);
        $this->assertEquals($number, json_decode($body, true)['data']['attributes']['number']);
    }
}
