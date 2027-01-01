<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extension;

use Flarum\Extension\ExtensionManager;
use Flarum\Extension\SecurityAdvisoriesFetcher;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\DriverInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;

class SecurityAdvisoriesTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
        ]);
    }

    private function packagistAnswers(Response ...$responses): void
    {
        $container = $this->app()->getContainer();

        $mail = $this->createStub(DriverInterface::class);
        $mail->method('canSend')->willReturn(true);

        $container->instance(DriverInterface::class, $mail);
        $container->instance(SecurityAdvisoriesFetcher::class, new SecurityAdvisoriesFetcher(
            $container->make(ExtensionManager::class),
            $container->make(SettingsRepositoryInterface::class),
            new Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
            $container->make(Queue::class),
            $container->make(TranslatorInterface::class),
            new NullLogger(),
            $container,
        ));
    }

    private function coreAdvisory(): Response
    {
        return new Response(200, [], json_encode(['advisories' => ['flarum/core' => [[
            'advisoryId' => 'PKSA-test',
            'title' => 'XSS via <comment> tags',
            'link' => 'https://example.com/advisory',
            'severity' => 'high',
            'affectedVersions' => '>=2.0',
        ]]]]));
    }

    private function sync(?int $userId): int
    {
        return $this->send(
            $this->request('POST', '/api/extensions/advisories/sync', $userId ? ['authenticatedAs' => $userId] : [])
                ->withAttribute('bypassCsrfToken', true)
        )->getStatusCode();
    }

    private function payload(): array
    {
        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);

        return json_decode(html_entity_decode($matches[1]), true)['securityAdvisories'];
    }

    #[Test]
    public function only_admins_can_check(): void
    {
        $this->packagistAnswers($this->coreAdvisory());

        $this->assertSame(403, $this->sync(null));
        $this->assertSame(403, $this->sync(2));
        $this->assertNull($this->payload()['checkedAt']);
    }

    #[Test]
    public function a_check_shows_the_advisories_in_the_admin_panel(): void
    {
        $this->packagistAnswers($this->coreAdvisory());

        $this->assertSame(200, $this->sync(1));
        $this->assertSame(['PKSA-test'], array_column($this->payload()['advisories'], 'id'));
    }

    #[Test]
    public function a_failed_check_is_reported(): void
    {
        $this->packagistAnswers(new Response(503));

        $this->assertSame(500, $this->sync(1));
    }

    #[Test]
    public function the_command_emails_admins(): void
    {
        $this->setting(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $this->packagistAnswers($this->coreAdvisory());

        $sent = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event) use (&$sent): void {
            $sent[$event->message->getTo()[0]->getAddress()] = $event->message->getHtmlBody();
        });

        $output = $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);

        $this->assertStringContainsString('XSS via <comment> tags', $output);
        $this->assertSame(['admin@machine.local'], array_keys($sent));
        $this->assertStringContainsString('flarum/core: XSS via &lt;comment&gt; tags', $sent['admin@machine.local']);
        $this->assertStringContainsString('<a href="https://example.com/advisory">', $sent['admin@machine.local']);
    }

    #[Test]
    public function an_admin_who_cannot_be_emailed_does_not_keep_the_others_from_it(): void
    {
        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'second', 'email' => 'second@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'third', 'email' => 'third@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'unconfirmed', 'email' => 'unconfirmed@machine.local', 'is_email_confirmed' => 0],
            ],
            'group_user' => [['group_id' => 1, 'user_id' => 3], ['group_id' => 1, 'user_id' => 4], ['group_id' => 1, 'user_id' => 5]],
        ]);
        $this->setting(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $this->packagistAnswers($this->coreAdvisory(), $this->coreAdvisory());

        $sent = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event) use (&$sent): void {
            $address = $event->message->getTo()[0]->getAddress();

            if ($address === 'second@machine.local') {
                throw new TransportException('mailbox unavailable');
            }

            $sent[] = $address;
        });

        $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);
        $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);

        $this->assertEqualsCanonicalizing(['admin@machine.local', 'third@machine.local'], $sent);
    }

    #[Test]
    public function a_broken_translation_does_not_keep_the_others_from_it(): void
    {
        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'second', 'email' => 'second@machine.local', 'is_email_confirmed' => 1, 'preferences' => '{"locale":"xx"}'],
                ['id' => 4, 'username' => 'third', 'email' => 'third@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [['group_id' => 1, 'user_id' => 3], ['group_id' => 1, 'user_id' => 4]],
        ]);
        $this->setting(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $this->packagistAnswers($this->coreAdvisory(), $this->coreAdvisory());

        $container = $this->app()->getContainer();
        $container->make('translator')->addResource('array', ['core.email.security_advisories.subject' => '{broken'], 'xx', 'messages+intl-icu');

        $sent = [];
        $container->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event) use (&$sent): void {
            $sent[] = $event->message->getTo()[0]->getAddress();
        });

        $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);
        $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);

        $this->assertEqualsCanonicalizing(['admin@machine.local', 'third@machine.local'], $sent);
    }

    #[Test]
    public function the_admin_panel_loads_with_a_mail_driver_that_throws(): void
    {
        $this->app()->getContainer()->bind(DriverInterface::class, fn () => throw new RuntimeException('broken driver'));

        $this->assertNull($this->payload()['checkedAt']);
    }

    #[Test]
    public function when_nobody_can_be_emailed_it_is_tried_again(): void
    {
        $this->setting(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $this->packagistAnswers($this->coreAdvisory(), $this->coreAdvisory(), $this->coreAdvisory());

        $reachable = false;
        $sent = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen(MessageSending::class, function (MessageSending $event) use (&$reachable, &$sent): void {
            if (! $reachable) {
                throw new TransportException('mail server unreachable');
            }

            $sent[] = $event->message->getTo()[0]->getAddress();
        });

        $output = $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);
        $this->assertStringContainsString('mail server unreachable', $output);

        $reachable = true;
        $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);
        $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);

        $this->assertSame(['admin@machine.local'], $sent);
    }

    #[Test]
    public function without_a_confirmed_admin_it_waits_for_one(): void
    {
        $this->setting(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $this->packagistAnswers($this->coreAdvisory());

        User::query()->whereKey(1)->update(['is_email_confirmed' => false]);

        $this->runCommand(['command' => 'extensions:sync-advisories', '--notify' => true]);

        $this->assertNull($this->app()->getContainer()->make(SettingsRepositoryInterface::class)->get(SecurityAdvisoriesFetcher::NOTIFIED_KEY));
    }

    #[Test]
    public function the_daily_check_is_scheduled_by_default(): void
    {
        $this->assertStringContainsString('extensions:sync-advisories', $this->runCommand(['command' => 'schedule:list']));
    }

    #[Test]
    public function the_daily_check_can_be_turned_off(): void
    {
        $this->setting(SecurityAdvisoriesFetcher::CHECK_DAILY_SETTING, '0');

        $this->assertStringNotContainsString('extensions:sync-advisories', $this->runCommand(['command' => 'schedule:list']));
    }
}
