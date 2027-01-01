<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\tests\integration\api\NotificationsTest;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Mail\Event\EmailSendFailed;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class NotificationsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-mentions');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'acme', 'email' => 'acme@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => __CLASS__, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'last_post_number' => 2, 'last_post_id' => 2],
                ['id' => 2, 'title' => __CLASS__, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 3, 'comment_count' => 1, 'last_post_number' => 1, 'last_post_id' => 3],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'created_at' => Carbon::createFromDate(1975, 5, 21)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 1],
                ['id' => 2, 'discussion_id' => 1, 'created_at' => Carbon::createFromDate(1975, 5, 21)->toDateTimeString(), 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 2],
                ['id' => 3, 'discussion_id' => 2, 'created_at' => Carbon::createFromDate(1975, 5, 21)->toDateTimeString(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 1],
            ],
            'group_user' => [
                ['group_id' => Group::MEMBER_ID, 'user_id' => 2],
            ],
        ]);
    }

    #[Test]
    public function a_discussion_is_created_when_its_mention_emails_fail(): void
    {
        $this->setting('mail_driver', 'smtp');
        $this->setting('mail_host', '127.0.0.1');
        $this->setting('mail_port', '1');

        $failed = [];
        $this->extend((new Extend\Event())->listen(EmailSendFailed::class, function (EmailSendFailed $event) use (&$failed): void {
            $failed[] = $event->recipient?->email;
        }));

        $this->app();

        $mentioned = User::query()->findOrFail(3);
        $mentioned->setNotificationPreference('userMentioned', 'email', true);
        $mentioned->save();

        $response = $this->send(
            $this->request('POST', '/api/discussions', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'Mentioning acme', 'content' => 'Hello @"acme"#3']]],
            ])
        );

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, Discussion::query()->where('title', 'Mentioning acme')->count());
        $this->assertSame(1, $mentioned->getUnreadNotificationCount());
        $this->assertSame(['acme@machine.local'], $failed);
    }

    #[Test]
    public function approving_reply_sends_mention_notification()
    {
        $this->extensions = ['flarum-flags', 'flarum-approval', 'flarum-mentions'];

        $this->app();

        $this->database()
            ->table('group_permission')
            ->where('group_id', Group::MEMBER_ID)
            ->where('permission', 'discussion.replyWithoutApproval')
            ->delete();

        /** @var User $mainUser */
        $mainUser = User::query()->find(3);

        $this->assertEquals(0, $mainUser->getUnreadNotificationCount());

        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'content' => '@"mainUser"#p2',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['id' => 1]],
                        ],
                    ]
                ]
            ])
        );

        $this->assertEquals(0, $mainUser->getUnreadNotificationCount());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->send(
            $this->request('PATCH', '/api/posts/'.$json['data']['id'], [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'isApproved' => 1,
                        ]
                    ]
                ]
            ])
        );

        $this->assertEquals(1, $mainUser->getUnreadNotificationCount());
    }

    #[Test]
    public function post_mention_notification_content_includes_the_reply_discussion_id()
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'content' => '@"mainUser"#p2',
                        ],
                        'relationships' => [
                            'discussion' => ['data' => ['id' => 2]],
                        ],
                    ]
                ]
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        /** @var User $mainUser */
        $mainUser = User::query()->find(3);
        $notification = $mainUser->notifications()
            ->where('type', 'postMentioned')
            ->first();

        $this->assertNotNull($notification);
        $this->assertEquals([
            'replyNumber' => 2,
            'discussionId' => 2,
        ], $notification->data);
    }
}
