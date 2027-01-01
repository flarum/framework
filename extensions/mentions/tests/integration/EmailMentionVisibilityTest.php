<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\integration;

use Carbon\Carbon;
use Closure;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Mentions\Notification\GroupMentionedBlueprint;
use Flarum\Mentions\Notification\PostMentionedBlueprint;
use Flarum\Mentions\Notification\UserMentionedBlueprint;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Job\SendEmailNotificationJob;
use Flarum\Notification\MailableInterface;
use Flarum\Notification\NotificationMailer;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;

class EmailMentionVisibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-mentions');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'staff', 'email' => 'staff@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'secretauthor', 'email' => 'secretauthor@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Ninja', 'name_plural' => 'Ninjas', 'is_hidden' => true],
                ['id' => 11, 'name_singular' => 'Helper', 'name_plural' => 'Helpers', 'is_hidden' => false],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 11],
            ],
            'group_permission' => [
                ['group_id' => 11, 'permission' => 'viewHiddenGroups'],
                ['group_id' => 11, 'permission' => 'tag4.viewForum'],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'is_restricted' => false],
                ['id' => 4, 'name' => 'Staff Room', 'slug' => 'staff-room', 'is_restricted' => true],
            ],
            Discussion::class => [
                ['id' => 2, 'title' => 'Public discussion', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 100, 'comment_count' => 2],
                ['id' => 3, 'title' => 'Secret plans', 'slug' => 'secret-plans', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 4, 'first_post_id' => 110, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 100, 'number' => 1, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t>first</t>'],
                ['id' => 110, 'number' => 1, 'discussion_id' => 3, 'created_at' => Carbon::now(), 'user_id' => 4, 'type' => 'comment', 'content' => '<t>secret</t>'],
                // As parsed before 2.1.2, a tag mention holds the character before it.
                ['id' => 101, 'number' => 2, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<r><GROUPMENTION groupname="Ninjas" id="10">@"Ninjas"#g10</GROUPMENTION> <GROUPMENTION groupname="Helpers" id="11">@"Helpers"#g11</GROUPMENTION><TAGMENTION id="1" slug="general" tagname="General"> #general</TAGMENTION><TAGMENTION id="4" slug="staff-room" tagname="Staff Room"> #staff-room</TAGMENTION><TAGMENTION id="99" slug="gone" tagname="Gone"> #gone</TAGMENTION> <POSTMENTION displayname="admin" id="100" number="1" discussionid="2">@"admin"#p100</POSTMENTION> <POSTMENTION displayname="secretauthor" id="110" number="1" discussionid="3">@"secretauthor"#p110</POSTMENTION></r>'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 4],
            ],
        ]);
    }

    public static function notifications(): array
    {
        return [
            'group mentioned' => [GroupMentionedBlueprint::class],
            'user mentioned' => [UserMentionedBlueprint::class],
            'post mentioned' => [PostMentionedBlueprint::class],
        ];
    }

    #[Test]
    #[DataProvider('notifications')]
    public function emails_describe_what_their_recipient_can_see(string $blueprintClass)
    {
        $email = $this->emailTo(3, $this->blueprint($blueprintClass));

        foreach (['@Ninjas', '@Helpers', '/t/general', '>Staff Room<', '/t/staff-room', 'Gone', 'secretauthor', '/d/3-secret-plans/1'] as $described) {
            $this->assertStringContainsString($described, $email->getHtmlBody());
        }

        $this->assertStringContainsString('@"Ninjas"#g10 @"Helpers"#g11 #general #staff-room #gone @"admin"#p100 @"secretauthor"#p110', $email->getTextBody());

        foreach ([$email->getHtmlBody(), $email->getTextBody()] as $body) {
            $this->assertStringNotContainsString('[not available]', $body);
            $this->assertStringNotContainsString('[unknown]', $body);
        }
    }

    #[Test]
    #[DataProvider('notifications')]
    public function emails_do_not_describe_what_their_recipient_cannot_see(string $blueprintClass)
    {
        $email = $this->emailTo(2, $this->blueprint($blueprintClass));

        foreach ([$email->getHtmlBody(), $email->getTextBody()] as $body) {
            foreach (['Ninjas', 'Staff Room', 'staff-room', 'secretauthor', 'secret-plans'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $body);
            }
        }

        $this->assertStringContainsString('@Helpers', $email->getHtmlBody());
        $this->assertStringContainsString('/t/general', $email->getHtmlBody());
        $this->assertStringContainsString('@[not available] @"Helpers"#g11 #general [not available] #gone @"admin"#p100 [unknown]', $email->getTextBody());
    }

    #[Test]
    #[DataProvider('notifications')]
    public function a_queued_email_is_not_sent_once_its_recipient_cannot_see_the_post(string $blueprintClass)
    {
        $notification = $this->blueprint($blueprintClass);

        $this->assertSame(0, $this->emailsSentAfter(fn () => Post::query()->whereKey(101)->update(['hidden_at' => Carbon::now()]), $notification));
        $this->assertSame(0, $this->emailsSentAfter(fn () => Post::query()->whereKey(101)->delete(), $notification));
    }

    /**
     * It names that discussion, which the reply need not be in.
     */
    #[Test]
    public function an_email_about_a_reply_is_not_sent_once_the_discussion_replied_to_is_hidden()
    {
        $this->app();

        // By a reply in discussion 2 to a post in discussion 3, which user 2 cannot see.
        $notification = new PostMentionedBlueprint(CommentPost::query()->findOrFail(110), CommentPost::query()->findOrFail(101));

        $this->assertSame(0, $this->emailsSentAfter(fn () => null, $notification));
    }

    #[Test]
    #[DataProvider('notifications')]
    public function a_queued_email_is_sent_while_its_recipient_can_see_the_post(string $blueprintClass)
    {
        $this->assertSame(1, $this->emailsSentAfter(fn () => null, $this->blueprint($blueprintClass)));
    }

    #[Test]
    public function recipients_of_the_same_notification_do_not_share_what_they_see()
    {
        $notification = $this->blueprint(GroupMentionedBlueprint::class);

        foreach ([3, 2, 3] as $recipientId) {
            $email = $this->emailTo($recipientId, $notification);

            $this->assertSame($recipientId === 3, str_contains($email->getHtmlBody(), 'Ninjas'));
            $this->assertSame($recipientId === 3, str_contains($email->getTextBody(), 'Ninjas'));
        }
    }

    #[Test]
    public function mentioned_posts_loaded_for_someone_else_are_not_reused()
    {
        $this->app();

        $post = CommentPost::query()->findOrFail(101);
        $hiddenPost = CommentPost::query()->findOrFail(110);

        $post->setRelation('mentionsPosts', new Collection([$hiddenPost]));
        $this->assertStringNotContainsString('secretauthor', $post->formatContentFor(User::query()->findOrFail(2)));

        $post->setRelation('mentionsPosts', new Collection());
        $this->assertStringContainsString('secretauthor', $post->formatContentFor(User::query()->findOrFail(3)));
        $this->assertStringContainsString('@"secretauthor"#p110', $post->getContentFor(User::query()->findOrFail(3)));
    }

    #[Test]
    public function deleted_groups_are_not_named_in_either_part()
    {
        $this->app();

        $post = new CommentPost();
        $post->parsed_content = '<r><GROUPMENTION groupname="Disbanded" id="98">@"Disbanded"#g98</GROUPMENTION></r>';
        $viewer = User::query()->findOrFail(3);

        $this->assertStringContainsString('@[not available]', $post->formatContentFor($viewer));
        $this->assertSame('@[not available]', $post->getContentFor($viewer));
    }

    public static function charactersBeforeATagMention(): array
    {
        return [
            'none' => ['', ''],
            'space' => [' ', ' '],
            'bracket' => ['(', '('],
            'at sign' => ['@', '@'],
            'ampersand' => ['&amp;', '&'],
            'emoji' => ['&#127881;', "\u{1F389}"],
        ];
    }

    #[Test]
    #[DataProvider('charactersBeforeATagMention')]
    public function the_character_before_a_hidden_tag_is_kept(string $xml, string $text)
    {
        $this->app();

        $post = new CommentPost();
        $post->parsed_content = '<r><TAGMENTION id="4" slug="staff-room" tagname="Staff Room">'.$xml.'#staff-room</TAGMENTION></r>';

        $this->assertSame($text.'[not available]', $post->getContentFor(User::query()->findOrFail(2)));
    }

    #[Test]
    public function the_source_given_to_editors_is_complete()
    {
        $this->app();

        $this->assertSame(
            '@"Ninjas"#g10 @"Helpers"#g11 #general #staff-room #gone @"admin"#p100 @"secretauthor"#p110',
            CommentPost::query()->findOrFail(101)->content
        );
    }

    private function emailsSentAfter(Closure $change, MailableInterface&BlueprintInterface $blueprint): int
    {
        $container = $this->app()->getContainer();
        $sent = 0;

        $container->make(Dispatcher::class)->listen(MessageSending::class, function () use (&$sent): void {
            $sent++;
        });

        $job = new SendEmailNotificationJob($blueprint, User::query()->findOrFail(2));
        $change();
        $container->call([$job, 'handle']);

        return $sent;
    }

    private function blueprint(string $class): MailableInterface&BlueprintInterface
    {
        $this->app();

        $post = CommentPost::query()->findOrFail(101);

        return $class === PostMentionedBlueprint::class
            ? new PostMentionedBlueprint(CommentPost::query()->findOrFail(100), $post)
            : new $class($post);
    }

    private function emailTo(int $userId, MailableInterface&BlueprintInterface $blueprint): Email
    {
        $container = $this->app()->getContainer();
        $email = null;

        $container->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event) use (&$email): void {
            $email = $event->message;
        });

        $container->make(NotificationMailer::class)->send($blueprint, User::query()->findOrFail($userId));

        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
