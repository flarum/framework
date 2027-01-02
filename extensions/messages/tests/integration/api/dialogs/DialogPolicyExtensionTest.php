<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialogs;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Messages\Access\DialogPolicy;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * Another extension's policy decides what a member may do in a conversation,
 * and the conversation says so.
 */
class DialogPolicyExtensionTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected const FLAGS = [
        'rename' => 'canRename',
        'sendMessage' => 'canSendMessage',
        'addMembers' => 'canAddMembers',
        'removeMembers' => 'canRemoveMembers',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        AliceMayNot::$abilities = [];
        AliceMayNot::$forceAllow = false;

        $this->extension('flarum-messages', 'flarum-likes');
        $this->setting('flarum-messages.allow_group_names', '1');
        $this->extend((new Extend\Policy())->modelPolicy(Dialog::class, AliceMayNot::class));

        $now = Carbon::now()->subHour();

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'dave', 'email' => 'dave@machine.local', 'is_email_confirmed' => 1],
            ],
            // Started by alice, who may therefore take people out.
            Dialog::class => [
                ['id' => 90, 'type' => 'group', 'user_id' => 3, 'first_message_id' => 90, 'last_message_id' => 90, 'last_message_at' => $now, 'created_at' => $now],
                ['id' => 91, 'type' => 'direct', 'user_id' => 4, 'first_message_id' => 91, 'last_message_id' => 92, 'last_message_at' => $now, 'created_at' => $now],
            ],
            DialogMessage::class => [
                ['id' => 90, 'dialog_id' => 90, 'user_id' => 4, 'content' => '<t><p>Hi all</p></t>', 'number' => 1, 'created_at' => $now],
                ['id' => 91, 'dialog_id' => 91, 'user_id' => 4, 'content' => '<t><p>Hi alice</p></t>', 'number' => 1, 'created_at' => $now],
                ['id' => 92, 'dialog_id' => 91, 'user_id' => 3, 'content' => '<t><p>Hi bob</p></t>', 'number' => 2, 'created_at' => $now],
            ],
            'dialog_user' => [
                ['dialog_id' => 91, 'user_id' => 3, 'joined_at' => $now, 'is_recipient' => true, 'left_at' => null],
                ['dialog_id' => 91, 'user_id' => 4, 'joined_at' => $now, 'is_recipient' => true, 'left_at' => null],
                ['dialog_id' => 90, 'user_id' => 3, 'joined_at' => $now, 'is_recipient' => true, 'left_at' => null],
                ['dialog_id' => 90, 'user_id' => 4, 'joined_at' => $now, 'is_recipient' => true, 'left_at' => null],
                ['dialog_id' => 90, 'user_id' => 5, 'joined_at' => $now, 'is_recipient' => true, 'left_at' => null],
                ['dialog_id' => 90, 'user_id' => 6, 'joined_at' => $now, 'is_recipient' => false, 'left_at' => $now],
            ],
        ]);
    }

    public static function abilities(): array
    {
        return array_map(fn (string $ability): array => [$ability], array_combine(array_keys(self::FLAGS), array_keys(self::FLAGS)));
    }

    protected function flags(string $path, int $actor): array
    {
        $response = $this->send($this->request('GET', $path, ['authenticatedAs' => $actor]));
        $data = json_decode((string) $response->getBody(), true)['data'];
        $dialog = isset($data['id']) ? $data : collect($data)->firstWhere('id', '90');

        return array_intersect_key($dialog['attributes'], array_flip([...self::FLAGS, 'canRemoveAdministrators']));
    }

    protected function rename(int $actor): ResponseInterface
    {
        return $this->send($this->request('PATCH', '/api/dialogs/90', [
            'authenticatedAs' => $actor,
            'json' => ['data' => ['type' => 'dialogs', 'id' => '90', 'attributes' => ['name' => 'Ski trip']]],
        ]));
    }

    protected function bringBackDave(): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/dialogs/90/add-members', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['attributes' => ['users' => [['id' => 6]]]]],
        ]));
    }

    #[Test]
    #[DataProvider('abilities')]
    public function a_denied_ability_is_reported_as_such_on_the_conversation(string $ability): void
    {
        AliceMayNot::$abilities = [$ability];

        $expected = array_fill_keys(array_values(self::FLAGS), true);
        $expected[self::FLAGS[$ability]] = false;

        // Only said to those who may take anyone out.
        if ($ability !== 'removeMembers') {
            $expected['canRemoveAdministrators'] = false;
        }

        $this->assertEquals($expected, $this->flags('/api/dialogs/90', 3));
        $this->assertEquals($expected, $this->flags('/api/dialogs', 3));
        $this->assertTrue($this->flags('/api/dialogs/90', 4)['canSendMessage'], 'Bob is not restricted.');
    }

    #[Test]
    public function a_member_denied_renaming_cannot_name_the_group(): void
    {
        AliceMayNot::$abilities = ['rename'];

        $this->assertEquals(403, $this->rename(3)->getStatusCode());
        $this->assertNull(Dialog::query()->findOrFail(90)->name);
        $this->assertSame(0, DialogMessage::query()->where('type', DialogMessage::RENAMED)->count());

        $this->assertEquals(200, $this->rename(4)->getStatusCode());
        $this->assertEquals('Ski trip', Dialog::query()->findOrFail(90)->name);
    }

    #[Test]
    public function no_policy_can_allow_naming_where_the_forum_does_not(): void
    {
        $this->setting('flarum-messages.allow_group_names', '0');
        AliceMayNot::$forceAllow = true;

        $this->assertFalse($this->flags('/api/dialogs/90', 3)['canRename']);
        $this->assertEquals(403, $this->rename(3)->getStatusCode());
        $this->assertNull(Dialog::query()->findOrFail(90)->name);
    }

    #[Test]
    public function a_member_denied_removing_members_cannot_bring_back_those_who_left(): void
    {
        AliceMayNot::$abilities = ['removeMembers'];

        $this->assertEquals(422, $this->bringBackDave()->getStatusCode());
    }

    #[Test]
    public function whoever_started_the_group_brings_back_those_who_left_when_nothing_denies_it(): void
    {
        $this->assertEquals(200, $this->bringBackDave()->getStatusCode());
    }

    protected function writeTo(int $userId): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/dialog-messages', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'dialog-messages', 'attributes' => ['content' => 'Hello', 'users' => [['id' => $userId]]]]],
        ]));
    }

    protected function patchMessage(int $id, array $attributes): ResponseInterface
    {
        return $this->send($this->request('PATCH', "/api/dialog-messages/$id", [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'dialog-messages', 'id' => (string) $id, 'attributes' => $attributes]],
        ]));
    }

    #[Test]
    public function a_member_denied_sending_cannot_continue_the_conversation_by_naming_its_other_member(): void
    {
        AliceMayNot::$abilities = ['sendMessage'];

        $this->assertEquals(403, $this->writeTo(4)->getStatusCode());
        $this->assertSame(2, DialogMessage::query()->where('dialog_id', 91)->count());

        $this->assertEquals(201, $this->writeTo(5)->getStatusCode(), 'A new conversation is not one she is denied sending in.');
    }

    #[Test]
    public function naming_the_other_member_continues_the_conversation_when_nothing_denies_it(): void
    {
        $this->assertEquals(201, $this->writeTo(4)->getStatusCode());
        $this->assertSame(3, DialogMessage::query()->where('dialog_id', 91)->count());
    }

    #[Test]
    public function a_member_denied_sending_cannot_edit_delete_restore_or_like_there(): void
    {
        $this->app();
        $alice = User::query()->findOrFail(3);
        $own = DialogMessage::query()->findOrFail(92);
        $bobs = DialogMessage::query()->findOrFail(91);

        $this->assertTrue($alice->can('edit', $own));
        $this->assertTrue($alice->can('hide', $own));
        $this->assertTrue($alice->can('like', $bobs));

        AliceMayNot::$abilities = ['sendMessage'];

        $this->assertEquals(403, $this->patchMessage(92, ['content' => 'Changed'])->getStatusCode());
        $this->assertEquals(403, $this->patchMessage(92, ['isHidden' => true])->getStatusCode());
        $this->assertFalse($alice->can('like', $bobs));

        $own->forceFill(['hidden_at' => Carbon::now(), 'hidden_user_id' => 3])->save();

        $this->assertEquals(403, $this->patchMessage(92, ['isHidden' => false])->getStatusCode());
    }

    #[Test]
    #[DataProvider('abilities')]
    public function someone_outside_the_conversation_may_do_nothing_in_it(string $ability): void
    {
        $this->app();

        $dialog = Dialog::query()->findOrFail(90);
        $alice = User::query()->findOrFail(3);
        // An administrator, but not a member.
        $outsider = User::query()->findOrFail(1);

        $this->assertTrue($alice->can($ability, $dialog));
        $this->assertFalse($outsider->can($ability, $dialog));

        DialogPolicy::whileVisible($alice, $dialog, function () use ($ability, $dialog, $outsider) {
            $this->assertFalse($outsider->can($ability, $dialog), 'Known to be visible to alice only.');
        });

        $this->database()->table('dialog_user')->where('dialog_id', 90)->where('user_id', 3)->update(['left_at' => Carbon::now()]);

        $this->assertFalse($alice->can($ability, $dialog), 'Not remembered from before she left.');
    }
}

class AliceMayNot extends AbstractPolicy
{
    /** @var string[] */
    public static array $abilities = [];

    public static bool $forceAllow = false;

    public function can(User $actor, string $ability, Dialog $dialog): ?string
    {
        if (self::$forceAllow) {
            return $this->forceAllow();
        }

        return $actor->id === 3 && in_array($ability, self::$abilities, true) ? $this->deny() : null;
    }
}
