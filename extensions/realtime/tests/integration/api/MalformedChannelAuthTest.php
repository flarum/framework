<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;

class MalformedChannelAuthTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-messages', 'flarum-realtime');
        $this->setting('flarum-realtime.typing-indicator', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Open', 'user_id' => 1, 'created_at' => Carbon::now(), 'comment_count' => 1, 'is_private' => false],
            ],
            'tags' => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'position' => 0, 'is_restricted' => false],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'flarum-realtime.view-all-typing'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'user.viewLastSeenAt'],
            ],
        ]);
    }

    #[Test]
    #[DataProvider('channels')]
    public function every_kind_of_channel_accepts_a_valid_socket_id(string $channel): void
    {
        $this->assertAnswer(200, ['channel_name' => $channel, 'socket_id' => '123.456']);
    }

    #[Test]
    #[DataProvider('malformedSocketIds')]
    public function a_malformed_socket_id_is_a_bad_request(string $channel, array $socket): void
    {
        $this->assertAnswer(400, ['channel_name' => $channel, ...$socket]);
    }

    #[Test]
    #[DataProvider('malformedChannelNames')]
    public function a_malformed_channel_name_is_a_bad_request(array $channel): void
    {
        $this->assertAnswer(400, [...$channel, 'socket_id' => '123.456']);
    }

    #[Test]
    #[DataProvider('channels')]
    public function a_channel_name_with_a_trailing_newline_is_refused(string $channel): void
    {
        $this->assertAnswer(403, ['channel_name' => $channel."\n", 'socket_id' => '123.456']);
    }

    /**
     * PostgreSQL refuses to compare a number beyond the id column's range.
     */
    #[Test]
    #[DataProvider('channelsLookingUpAnId')]
    public function an_id_beyond_the_columns_range_is_refused(string $channel): void
    {
        $this->assertAnswer(403, ['channel_name' => $channel.'=99999999999', 'socket_id' => '123.456']);
    }

    public static function channelsLookingUpAnId(): array
    {
        return [
            ['private-typing'],
            ['private-typingIdentified'],
            ['private-privateMessageTyping'],
            ['private-privateMessageTypingIdentified'],
            ['private-index-typing-tag'],
        ];
    }

    public static function channels(): array
    {
        return [
            'forum-wide typing' => ['private-typing-activity'],
            'index typing' => ['private-index-typing-tag=1'],
            'user' => ['private-user=2'],
            'discussion typing' => ['private-typing=1'],
            'presence' => ['presence-online'],
        ];
    }

    public static function malformedSocketIds(): iterable
    {
        $sockets = [
            'missing' => [],
            'null' => ['socket_id' => null],
            'empty' => ['socket_id' => ''],
            'an array' => ['socket_id' => ['123.456']],
            'not numeric' => ['socket_id' => 'abc'],
            'three parts' => ['socket_id' => '1.2.3'],
            'a trailing newline' => ['socket_id' => "1.2\n"],
        ];

        foreach (self::channels() as $kind => [$channel]) {
            foreach ($sockets as $name => $socket) {
                yield "$kind, $name" => [$channel, $socket];
            }
        }
    }

    public static function malformedChannelNames(): array
    {
        return [
            'missing' => [[]],
            'null' => [['channel_name' => null]],
            'empty' => [['channel_name' => '']],
            'an array' => [['channel_name' => ['private-user=2']]],
        ];
    }

    private function assertAnswer(int $status, array $body): void
    {
        $log = new TestHandler();
        $this->app()->getContainer()->make(LoggerInterface::class)->pushHandler($log);

        $response = $this->send($this->request('POST', '/api/websocket/auth', [
            'authenticatedAs' => 2,
            'json' => $body,
        ]));

        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], array_map(fn ($record) => $record->message, $log->getRecords()));
    }
}
