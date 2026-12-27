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
 * A member who can't view the forum sees only themselves among users, but
 * whether they may write in a direct conversation still turns on the other
 * member, who here can no longer reply.
 */
class SendPermissionWithoutViewForumTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages', 'flarum-likes');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                // Unconfirmed, so only the Guest group's permissions: she can't send messages.
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 0],
            ],
            Dialog::class => [
                ['id' => 201, 'type' => 'direct', 'first_message_id' => 201, 'last_message_id' => 202, 'last_message_at' => Carbon::now()->subMinute(), 'created_at' => Carbon::now()->subHour()],
            ],
            DialogMessage::class => [
                ['id' => 201, 'dialog_id' => 201, 'user_id' => 5, 'content' => '<t><p>Hi Alice</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subHour()],
                ['id' => 202, 'dialog_id' => 201, 'user_id' => 3, 'content' => '<t><p>Hi Carol</p></t>', 'number' => 2, 'created_at' => Carbon::now()->subMinute()],
            ],
            'dialog_user' => [
                ['dialog_id' => 201, 'user_id' => 3, 'joined_at' => Carbon::now(), 'last_read_message_id' => 202],
                ['dialog_id' => 201, 'user_id' => 5, 'joined_at' => Carbon::now()],
            ],
        ]);
    }

    public static function viewForum(): array
    {
        return ['with viewForum' => [true], 'without viewForum' => [false]];
    }

    protected function withViewForum(bool $viewForum): void
    {
        if (! $viewForum) {
            $this->database()->table('group_permission')->where('permission', 'viewForum')->delete();
        }
    }

    protected function get(string $path, array $query = []): array
    {
        $response = $this->send($this->request('GET', $path, ['authenticatedAs' => 3])->withQueryParams($query));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function the_conversation_list_does_not_offer_to_send(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $body = $this->get('/api/dialogs');

        $this->assertFalse($body['data'][0]['attributes']['canSendMessage']);
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function the_conversation_list_offers_to_send_once_the_other_member_can_reply(bool $viewForum): void
    {
        $this->withViewForum($viewForum);
        $this->database()->table('users')->where('id', 5)->update(['is_email_confirmed' => 1]);

        $body = $this->get('/api/dialogs');

        $this->assertTrue($body['data'][0]['attributes']['canSendMessage']);
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function an_open_conversation_does_not_offer_to_send_to_someone_nobody_may_message(bool $viewForum): void
    {
        $this->extension('flarum-messages', 'flarum-likes', 'flarum-gdpr');
        $this->withViewForum($viewForum);
        $this->database()->table('dialogs')->where('id', 201)->update(['anyone_can_reply' => true]);
        $this->database()->table('users')->where('id', 5)->update(['anonymized' => 1]);

        $body = $this->get('/api/dialogs');

        $this->assertFalse($body['data'][0]['attributes']['canSendMessage']);
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function updating_the_conversation_does_not_offer_to_send(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $response = $this->send($this->request('PATCH', '/api/dialogs/201', ['authenticatedAs' => 3, 'json' => ['data' => [
            'type' => 'dialogs', 'id' => '201', 'attributes' => ['lastReadMessageId' => 202],
        ]]]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertFalse(json_decode((string) $response->getBody(), true)['data']['attributes']['canSendMessage']);
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function the_conversation_does_not_offer_to_send(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $body = $this->get('/api/dialogs/201');

        $this->assertFalse($body['data']['attributes']['canSendMessage']);
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function the_message_stream_does_not_offer_to_edit_hide_or_like(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $body = $this->get('/api/dialog-messages', ['filter' => ['dialog' => '201']]);
        $messages = array_column(array_map(fn (array $m) => ['id' => $m['id']] + $m['attributes'], $body['data']), null, 'id');

        $this->assertSame(
            ['canEdit' => false, 'canHide' => false, 'canLike' => false],
            ['canEdit' => $messages['202']['canEdit'] ?? null, 'canHide' => $messages['202']['canHide'] ?? null, 'canLike' => $messages['201']['canLike'] ?? null],
        );
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function the_conversation_list_does_not_offer_to_edit_or_hide_the_last_message(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $body = $this->get('/api/dialogs', ['include' => 'lastMessage']);
        $lastMessage = array_values(array_filter($body['included'], fn (array $item): bool => $item['type'] === 'dialog-messages'))[0];

        $this->assertSame(
            ['canEdit' => false, 'canHide' => false],
            ['canEdit' => $lastMessage['attributes']['canEdit'] ?? null, 'canHide' => $lastMessage['attributes']['canHide'] ?? null],
        );
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function a_single_message_does_not_offer_to_edit_or_hide(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $attributes = $this->get('/api/dialog-messages/202')['data']['attributes'];

        $this->assertSame(
            ['canEdit' => false, 'canHide' => false],
            ['canEdit' => $attributes['canEdit'] ?? null, 'canHide' => $attributes['canHide'] ?? null],
        );
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function the_members_serialised_are_still_only_those_the_actor_may_see(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $body = $this->get('/api/dialogs', ['include' => 'users']);

        $this->assertEqualsCanonicalizing($viewForum ? ['3', '5'] : ['3'], array_column($body['data'][0]['relationships']['users']['data'], 'id'));
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function a_like_notification_serialises_only_the_members_the_actor_may_see(bool $viewForum): void
    {
        $this->withViewForum($viewForum);
        $this->database()->table('notifications')->insert([
            'user_id' => 3, 'from_user_id' => 5, 'type' => 'messageLiked', 'subject_id' => 202, 'created_at' => Carbon::now(),
        ]);

        $body = $this->get('/api/notifications', ['include' => 'subject.dialog.users']);
        $dialog = array_values(array_filter($body['included'] ?? [], fn (array $item): bool => $item['type'] === 'dialogs'))[0] ?? null;

        $this->assertNotNull($dialog, json_encode($body));
        $this->assertEqualsCanonicalizing($viewForum ? ['3', '5'] : ['3'], array_column($dialog['relationships']['users']['data'], 'id'));
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function sending_is_refused(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $response = $this->send($this->request('POST', '/api/dialog-messages', ['authenticatedAs' => 3, 'json' => ['data' => [
            'type' => 'dialog-messages',
            'attributes' => ['content' => 'Hello'],
            'relationships' => ['dialog' => ['data' => ['type' => 'dialogs', 'id' => '201']]],
        ]]]));

        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    #[DataProvider('viewForum')]
    public function liking_is_refused(bool $viewForum): void
    {
        $this->withViewForum($viewForum);

        $response = $this->send($this->request('POST', '/api/dialog-messages/201/like', ['authenticatedAs' => 3]));

        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
    }
}
