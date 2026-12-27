<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\notifications;

use Carbon\Carbon;
use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Notification\Notification;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Serializing a user can read their groups: the policy behind their email does
 * (isAdmin()) for actors who may edit credentials, and so do fields extensions
 * add to users. The senders' groups have to be loaded with them, or each
 * sender's are looked up on their own.
 */
class SenderGroupsQueryCountTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * Below the repeated-query threshold, so a failure reports this test's own
     * assertion rather than the harness's N+1 detector.
     */
    protected const NOTIFICATIONS = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $users = [
            $this->normalUser(),
            ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
        ];
        $discussions = $notifications = [];

        // Each notification has a sender and a subject of its own: the list
        // groups notifications about the same subject.
        for ($k = 1; $k <= self::NOTIFICATIONS; $k++) {
            $users[] = ['id' => 10 + $k, 'username' => "sender$k", 'email' => "sender$k@machine.local", 'is_email_confirmed' => 1];
            $discussions[] = ['id' => $k, 'title' => "Discussion $k", 'comment_count' => 1, 'user_id' => 2];

            foreach ([1, 2, 3] as $recipient) {
                $notifications[] = ['user_id' => $recipient, 'from_user_id' => 10 + $k, 'type' => 'discussionRenamed', 'subject_id' => $k, 'created_at' => Carbon::now()->subMinutes($k)];
            }
        }

        $this->prepareDatabase([
            User::class => $users,
            Discussion::class => $discussions,
            Notification::class => $notifications,
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'user.editCredentials'],
            ],
        ]);
    }

    public static function actors(): array
    {
        return [
            'admin' => [1, true],
            'member' => [2, false],
            'moderator who may edit credentials' => [3, true],
        ];
    }

    #[Test]
    #[DataProvider('actors')]
    public function the_senders_have_their_groups_loaded_together(int $actorId, bool $seesEmails): void
    {
        // The first request pays for what the app caches (settings and the
        // like); compare two that don't.
        $this->listNotifications($actorId, 2, $seesEmails);

        $few = $this->listNotifications($actorId, 2, $seesEmails);
        $many = $this->listNotifications($actorId, self::NOTIFICATIONS, $seesEmails);

        $this->assertSame($few, $many, 'Listing notifications from more senders ran more group lookups.');
    }

    #[Test]
    public function a_field_reading_the_senders_groups_has_them_loaded_together_for_a_member(): void
    {
        $this->extend(
            (new Extend\ApiResource(UserResource::class))
                ->fields(fn (): array => [
                    Schema\Integer::make('groupCount')
                        ->get(fn (User $user) => $user->groups->count()),
                ])
        );

        $this->the_senders_have_their_groups_loaded_together(2, false);
    }

    /**
     * The number of queries listing notifications ran that read users' groups.
     */
    protected function listNotifications(int $actorId, int $limit, bool $seesEmails): int
    {
        $db = $this->database();
        $db->enableQueryLog();

        $response = $this->send(
            $this->request('GET', '/api/notifications', ['authenticatedAs' => $actorId])
                ->withQueryParams(['page' => ['limit' => $limit]])
        );

        $queries = $db->getQueryLog();
        $db->flushQueryLog();

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $document = json_decode($body, true);

        $this->assertCount($limit, $document['data']);

        $senders = collect($document['included'])
            ->where('type', 'users')
            ->filter(fn (array $user): bool => str_starts_with($user['attributes']['username'], 'sender'));

        $this->assertCount($limit, $senders);

        foreach ($senders as $sender) {
            $this->assertSame($seesEmails, isset($sender['attributes']['email']));
        }

        return collect($queries)->filter(fn (array $query): bool => str_contains($query['query'], 'group_user'))->count();
    }
}
