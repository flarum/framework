<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\mail;

use Flarum\Database\AbstractModel;
use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\Job\SendAbandonedExtensionsEmailJob;
use Flarum\Mail\Job\SendInformationalEmailJob;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Notification\NotificationMailer;
use Flarum\Testing\integration\TestCase;
use Flarum\User\AccountActivationMailer;
use Flarum\User\EmailConfirmationMailer;
use Flarum\User\Event\EmailChangeRequested;
use Flarum\User\Event\Registered;
use Flarum\User\Job\RequestPasswordResetJob;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class RecipientLocaleTest extends TestCase
{
    /** @var array<array{locale: string, text: string}> */
    private array $mails = [];

    private bool $failToSend = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'german', 'email' => 'german@machine.local', 'is_email_confirmed' => 0, 'preferences' => json_encode(['locale' => 'de'])],
            ],
        ]);
    }

    private function container(): Container
    {
        return $this->app()->getContainer();
    }

    private function locale(): string
    {
        return $this->container()->make(TranslatorInterface::class)->getLocale();
    }

    private function captureMails(): void
    {
        $this->container()->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event): void {
            $this->mails[] = ['locale' => $this->locale(), 'text' => $event->message->getTextBody()];

            if ($this->failToSend) {
                throw new RuntimeException('The mail server is down.');
            }
        });
    }

    private function sendMail(string $mail): void
    {
        $container = $this->container();
        $queue = $container->make(Queue::class);

        match ($mail) {
            'notification' => $container->make(NotificationMailer::class)->send(new LocaleTestBlueprint(), User::findOrFail(3)),
            'informational' => $queue->push(new SendInformationalEmailJob(
                email: 'german@machine.local',
                displayName: 'german',
                subject: 'Subject',
                body: 'Body',
                forumTitle: 'Forum',
                locale: 'de'
            )),
            'abandoned extensions' => $queue->push(new SendAbandonedExtensionsEmailJob(
                email: 'german@machine.local',
                username: 'german',
                subject: 'Subject',
                extensionLines: ['Line'],
                forumTitle: 'Forum',
                locale: 'de'
            )),
            'activation' => $container->make(AccountActivationMailer::class)->handle(new Registered(User::findOrFail(3))),
            'email change' => $container->make(EmailConfirmationMailer::class)->handle(new EmailChangeRequested(User::findOrFail(3), 'new@machine.local')),
            'password reset' => $queue->push(new RequestPasswordResetJob('german@machine.local')),
        };
    }

    public static function mails(): array
    {
        return [['notification'], ['informational'], ['abandoned extensions'], ...self::mailsWithLinks()];
    }

    public static function mailsWithLinks(): array
    {
        return [['activation'], ['email change'], ['password reset']];
    }

    #[Test]
    #[DataProvider('mails')]
    public function the_locale_is_restored_after_a_mail_in_the_recipients_locale(string $mail)
    {
        $this->captureMails();
        $this->container()->make(TranslatorInterface::class)->setLocale('fr');

        $this->sendMail($mail);

        $this->assertSame(['de'], array_column($this->mails, 'locale'));
        $this->assertSame('fr', $this->locale());
    }

    #[Test]
    #[DataProvider('mails')]
    public function the_locale_is_restored_when_a_mail_fails_to_send(string $mail)
    {
        $this->captureMails();
        $this->failToSend = true;
        $this->container()->make(TranslatorInterface::class)->setLocale('fr');

        try {
            $this->sendMail($mail);
            $this->fail('The mail should have failed to send.');
        } catch (RuntimeException $e) {
            $this->assertSame('The mail server is down.', $e->getMessage());
        }

        $this->assertSame(['de'], array_column($this->mails, 'locale'));
        $this->assertSame('fr', $this->locale());
    }

    #[Test]
    #[DataProvider('mailsWithLinks')]
    public function links_are_built_in_the_recipients_locale(string $mail)
    {
        $this->extend(new LocalePrefixedUrls());
        $this->captureMails();

        $this->sendMail($mail);

        $this->assertCount(1, $this->mails);
        $this->assertMatchesRegularExpression('~http://localhost/de/(confirm|reset)/~', $this->mails[0]['text']);
    }
}

/**
 * Prefixes route URLs with the current locale, as a localised-URLs extension would.
 */
class LocalePrefixedUrls implements ExtenderInterface
{
    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend(UrlGenerator::class, fn (UrlGenerator $url): object => new class($url, $container) extends UrlGenerator {
            public function __construct(private readonly UrlGenerator $url, private readonly Container $container)
            {
            }

            public function to(string $collection): RouteCollectionUrlGenerator
            {
                return new class($this->url->to($collection), $this->container) extends RouteCollectionUrlGenerator {
                    public function __construct(private readonly RouteCollectionUrlGenerator $url, private readonly Container $container)
                    {
                    }

                    public function route(string $name, array $parameters = []): string
                    {
                        $base = $this->url->base();
                        $locale = $this->container->make(TranslatorInterface::class)->getLocale();

                        return $base.'/'.$locale.substr($this->url->route($name, $parameters), strlen($base));
                    }

                    public function path(string $path): string
                    {
                        return $this->url->path($path);
                    }

                    public function base(): string
                    {
                        return $this->url->base();
                    }
                };
            }
        });
    }
}

class LocaleTestBlueprint implements BlueprintInterface, MailableInterface
{
    public function getFromUser(): ?User
    {
        return null;
    }

    public function getSubject(): ?AbstractModel
    {
        return null;
    }

    public function getData(): array
    {
        return [];
    }

    public static function getType(): string
    {
        return 'localeTest';
    }

    public static function getSubjectModel(): string
    {
        return User::class;
    }

    public function getEmailViews(): array
    {
        return ['text' => 'mail::plain.notification', 'html' => 'mail::html.notification'];
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return 'Subject';
    }
}
