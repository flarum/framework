<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Subscriptions\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Notification\Job\SendEmailNotificationJob;
use Flarum\Notification\NotificationMailer;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Subscriptions\Notification\NewPostBlueprint;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;

class EmailPreviewVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-subscriptions');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 2, 'title' => 'Public discussion', 'user_id' => 1, 'comment_count' => 1, 'created_at' => Carbon::now()],
                // Only its author and moderators can see a hidden discussion.
                ['id' => 3, 'title' => 'Hidden discussion', 'user_id' => 3, 'comment_count' => 1, 'created_at' => Carbon::now(), 'hidden_at' => Carbon::now()],
            ],
            Post::class => [
                ['id' => 10, 'number' => 1, 'discussion_id' => 2, 'user_id' => 1, 'type' => 'comment', 'created_at' => Carbon::now(), 'content' => '<r><URL url="http://localhost/d/3">http://localhost/d/3</URL></r>'],
            ],
        ]);
    }

    #[Test]
    public function the_preview_is_rendered_for_the_recipient()
    {
        $this->assertStringContainsString('>Hidden discussion</span>', $this->emailTo(3)->getHtmlBody());
        $this->assertStringNotContainsString('Hidden discussion', $this->emailTo(4)->getHtmlBody());
    }

    #[Test]
    public function the_plain_text_is_unparsed_for_the_recipient()
    {
        $this->extend((new Extend\Formatter)->unparse(
            fn (mixed $context, string $xml, ?User $viewer = null): string => '<t>Shown to '.($viewer->username ?? 'nobody').'</t>'
        ));

        $this->assertStringContainsString('Shown to alice', $this->emailTo(3)->getTextBody());
        $this->assertStringContainsString('Shown to bob', $this->emailTo(4)->getTextBody());
    }

    #[Test]
    public function a_queued_email_is_not_sent_once_the_reply_is_hidden()
    {
        $container = $this->app()->getContainer();
        $sent = 0;

        $container->make(Dispatcher::class)->listen(MessageSending::class, function () use (&$sent): void {
            $sent++;
        });

        $job = new SendEmailNotificationJob(new NewPostBlueprint(CommentPost::query()->findOrFail(10)), User::query()->findOrFail(4));

        Post::query()->whereKey(10)->update(['hidden_at' => Carbon::now()]);
        $container->call([$job, 'handle']);
        $this->assertSame(0, $sent);

        Post::query()->whereKey(10)->update(['hidden_at' => null]);
        $container->call([$job, 'handle']);
        $this->assertSame(1, $sent);
    }

    private function emailTo(int $userId): Email
    {
        $container = $this->app()->getContainer();
        $email = null;

        $container->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event) use (&$email): void {
            $email = $event->message;
        });

        $container->make(NotificationMailer::class)->send(
            new NewPostBlueprint(CommentPost::query()->findOrFail(10)),
            User::query()->findOrFail($userId)
        );

        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
