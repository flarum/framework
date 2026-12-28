<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class MessageTypingAuthTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages', 'flarum-realtime');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'outsider', 'email' => 'outsider@machine.local', 'is_email_confirmed' => 1],
            ],
            Dialog::class => [
                ['id' => 1, 'type' => 'direct', 'created_at' => Carbon::now()],
            ],
            'dialog_user' => [
                ['dialog_id' => 1, 'user_id' => 1, 'joined_at' => Carbon::now()],
                ['dialog_id' => 1, 'user_id' => 2, 'joined_at' => Carbon::now()],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'user.viewLastSeenAt'],
            ],
        ]);
    }

    #[Test]
    #[DataProvider('channels')]
    public function only_the_conversations_members_may_join(string $channel): void
    {
        $this->assertSame(200, $this->authorize($channel, 2));
        $this->assertSame(403, $this->authorize($channel, 3));
    }

    public static function channels(): array
    {
        return [
            ['private-privateMessageTyping=1'],
            ['private-privateMessageTypingIdentified=1'],
        ];
    }

    private function authorize(string $channel, int $userId): int
    {
        return $this->send($this->request('POST', '/api/websocket/auth', [
            'authenticatedAs' => $userId,
            'json' => ['channel_name' => $channel, 'socket_id' => '123.456'],
        ]))->getStatusCode();
    }
}
