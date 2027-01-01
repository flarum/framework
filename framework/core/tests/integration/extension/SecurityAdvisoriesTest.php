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

        $container->instance(SecurityAdvisoriesFetcher::class, new SecurityAdvisoriesFetcher(
            $container->make(ExtensionManager::class),
            $container->make(SettingsRepositoryInterface::class),
            new Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
            $container->make(Queue::class),
            $container->make(TranslatorInterface::class),
            new NullLogger(),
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

        $this->assertSame(['admin@machine.local', 'third@machine.local'], $sent);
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
