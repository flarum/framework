<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialogs;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageThrottler;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * A recipient Group hidden from the sender answers as one that can't be
 * messaged does, whatever its size and whoever is in it: being throttled or
 * not must not tell the two apart.
 */
class HiddenGroupLimitTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected const SENDER = 3;
    protected const MODERATOR = 40;

    protected const HIDDEN = 10;
    protected const HIDDEN_NOT_RECIPIENT = 11;
    protected const VISIBLE = 12;

    /** In both hidden Groups. */
    protected const MEMBER = 38;

    protected const OPEN = '/api/dialog-messages';
    protected const ADD = '/api/dialogs/90/add-members';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->setting('flarum-messages.recipient_groups', json_encode([self::HIDDEN, self::VISIBLE]));

        $this->prepareDatabase([
            User::class => array_map(
                fn (int $id): array => ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1],
                range(3, 40)
            ),
            Group::class => [
                ['id' => self::HIDDEN, 'name_singular' => 'Secret', 'name_plural' => 'Secrets', 'is_hidden' => 1],
                ['id' => self::HIDDEN_NOT_RECIPIENT, 'name_singular' => 'Other', 'name_plural' => 'Others', 'is_hidden' => 1],
                ['id' => self::VISIBLE, 'name_singular' => 'Helper', 'name_plural' => 'Helpers', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => self::MEMBER, 'group_id' => self::HIDDEN],
                ['user_id' => 39, 'group_id' => self::HIDDEN],
                ['user_id' => self::MEMBER, 'group_id' => self::HIDDEN_NOT_RECIPIENT],
                ['user_id' => 39, 'group_id' => self::HIDDEN_NOT_RECIPIENT],
                ['user_id' => 36, 'group_id' => self::VISIBLE],
                ['user_id' => 37, 'group_id' => self::VISIBLE],
                ['user_id' => self::MODERATOR, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['permission' => 'dialog.messageGroups', 'group_id' => Group::MEMBER_ID],
                ['permission' => 'viewHiddenGroups', 'group_id' => Group::MODERATOR_ID],
            ],
            Dialog::class => [
                ['id' => 90, 'type' => 'group', 'user_id' => self::SENDER, 'first_message_id' => 90, 'last_message_id' => 90, 'last_message_at' => Carbon::now()->subDay(), 'created_at' => Carbon::now()->subDay()],
            ],
            DialogMessage::class => [
                ['id' => 90, 'dialog_id' => 90, 'user_id' => self::SENDER, 'content' => '<t><p>Hi</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subDay()],
            ],
            'dialog_user' => [
                ['dialog_id' => 90, 'user_id' => self::SENDER, 'joined_at' => Carbon::now()->subDay()],
                ['dialog_id' => 90, 'user_id' => 4, 'joined_at' => Carbon::now()->subDay()],
                ['dialog_id' => 90, 'user_id' => self::MODERATOR, 'joined_at' => Carbon::now()->subDay()],
            ],
        ]);
    }

    /**
     * @param int[] $users
     * @param int[] $groups
     */
    protected function post(string $path, array $users, array $groups, int $as = self::SENDER): ResponseInterface
    {
        $ids = fn (array $ids): array => array_map(fn (int $id): array => ['id' => (string) $id], $ids);

        return $this->send($this->request('POST', $path, ['authenticatedAs' => $as, 'json' => [
            'data' => ['type' => 'dialog-messages', 'attributes' => ['content' => 'Hi', 'users' => $ids($users), 'groups' => $ids($groups)]],
        ]]));
    }

    /**
     * As many others as leave room for one more this hour, so that the two in
     * each Group are one too many.
     *
     * @return int[]
     */
    protected function allButOne(): array
    {
        return range(5, 3 + DialogMessageThrottler::$newRecipientsPerHour);
    }

    public static function paths(): array
    {
        return ['opening a conversation' => [self::OPEN], 'adding to a group' => [self::ADD]];
    }

    #[Test]
    #[DataProvider('paths')]
    public function a_hidden_groups_size_does_not_show_in_being_throttled(string $path): void
    {
        $other = $this->post($path, $this->allButOne(), [self::HIDDEN_NOT_RECIPIENT]);
        $hidden = $this->post($path, $this->allButOne(), [self::HIDDEN]);

        $this->assertSame(422, $other->getStatusCode());
        $this->assertSame(422, $hidden->getStatusCode());
        $this->assertSame((string) $other->getBody(), (string) $hidden->getBody());
    }

    #[Test]
    #[DataProvider('paths')]
    public function nor_when_a_group_they_may_address_is_named_with_it(string $path): void
    {
        $users = array_slice($this->allButOne(), 2);

        $this->assertSame(422, $this->post($path, $users, [self::VISIBLE, self::HIDDEN_NOT_RECIPIENT])->getStatusCode());
        $this->assertSame(422, $this->post($path, $users, [self::VISIBLE, self::HIDDEN])->getStatusCode());
    }

    #[Test]
    public function who_is_in_a_hidden_group_does_not_show_in_being_throttled(): void
    {
        $others = array_slice($this->allButOne(), 1);

        $this->assertSame(422, $this->post(self::OPEN, [...$others, self::MEMBER], [self::HIDDEN])->getStatusCode());
        $this->assertSame(422, $this->post(self::OPEN, [...$others, 35], [self::HIDDEN])->getStatusCode());
    }

    #[Test]
    #[DataProvider('paths')]
    public function groups_the_sender_may_address_still_count(string $path): void
    {
        $this->assertSame(429, $this->post($path, $this->allButOne(), [self::VISIBLE])->getStatusCode());
        $this->assertSame(429, $this->post($path, $this->allButOne(), [self::HIDDEN], as: self::MODERATOR)->getStatusCode());
    }

    #[Test]
    public function a_group_hidden_after_being_brought_in_still_counts_towards_the_hour(): void
    {
        $this->assertSame(200, $this->post(self::ADD, [], [self::VISIBLE])->getStatusCode());

        $this->database()->table('groups')->where('id', self::VISIBLE)->update(['is_hidden' => true]);

        // Two of the hour's allowance are used.
        $this->assertSame(429, $this->post(self::ADD, $this->allButOne(), [])->getStatusCode());
        $this->assertSame(422, $this->post(self::ADD, array_slice($this->allButOne(), 1), [])->getStatusCode());
    }

    #[Test]
    public function someone_joining_a_group_hidden_since_does_not_show_in_being_throttled(): void
    {
        $this->assertSame(200, $this->post(self::ADD, [], [self::VISIBLE])->getStatusCode());

        $this->database()->table('groups')->where('id', self::VISIBLE)->update(['is_hidden' => true]);
        $this->database()->table('group_user')->insert(['user_id' => 35, 'group_id' => self::VISIBLE]);

        $this->assertSame(422, $this->post(self::ADD, array_slice($this->allButOne(), 1), [])->getStatusCode());
    }

    #[Test]
    public function made_up_groups_do_not_tell_how_many_hidden_ones_a_conversation_has(): void
    {
        $unknown = range(900, 909);

        $before = $this->post(self::ADD, [], $unknown);
        $this->database()->table('dialog_group')->insert(['dialog_id' => 90, 'group_id' => self::HIDDEN]);
        $after = $this->post(self::ADD, [], $unknown);

        $this->assertSame(422, $before->getStatusCode());
        $this->assertSame((string) $before->getBody(), (string) $after->getBody());
    }

    #[Test]
    public function hidden_groups_still_count_towards_the_ten_a_conversation_may_have(): void
    {
        $more = range(20, 29);

        $this->setting('flarum-messages.recipient_groups', json_encode([self::HIDDEN, ...$more]));
        $this->prepareDatabase([
            Group::class => array_map(fn (int $id): array => ['id' => $id, 'name_singular' => "Group$id", 'name_plural' => "Groups$id", 'is_hidden' => 0], $more),
            'dialog_group' => array_map(fn (int $id): array => ['dialog_id' => 90, 'group_id' => $id], [self::HIDDEN, ...array_slice($more, 0, 8)]),
        ]);

        $this->assertSame(200, $this->post(self::ADD, [], [28])->getStatusCode());
        $this->assertSame(422, $this->post(self::ADD, [], [29])->getStatusCode());
        $this->assertSame(10, $this->database()->table('dialog_group')->where('dialog_id', 90)->count());
    }
}
