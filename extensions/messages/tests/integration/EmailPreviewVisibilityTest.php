<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\Notification\MessageReceivedBlueprint;
use Flarum\Notification\NotificationMailer;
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

        $this->extension('flarum-messages');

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
            Dialog::class => [
                ['id' => 102, 'type' => 'direct', 'last_message_id' => 102, 'created_at' => Carbon::now()],
            ],
            DialogMessage::class => [
                ['id' => 102, 'dialog_id' => 102, 'user_id' => 1, 'content' => '<r><URL url="http://localhost/d/3">http://localhost/d/3</URL></r>', 'number' => 1, 'created_at' => Carbon::now()],
            ],
            'dialog_user' => [
                ['dialog_id' => 102, 'user_id' => 1, 'joined_at' => Carbon::now()],
                ['dialog_id' => 102, 'user_id' => 3, 'joined_at' => Carbon::now()],
                ['dialog_id' => 102, 'user_id' => 4, 'joined_at' => Carbon::now()],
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

    private function emailTo(int $userId): Email
    {
        $container = $this->app()->getContainer();
        $email = null;

        $container->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event) use (&$email): void {
            $email = $event->message;
        });

        $container->make(NotificationMailer::class)->send(
            new MessageReceivedBlueprint(DialogMessage::query()->findOrFail(102)),
            User::query()->findOrFail($userId)
        );

        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
