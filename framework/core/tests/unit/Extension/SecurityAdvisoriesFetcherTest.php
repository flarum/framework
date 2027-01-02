<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Extension;

use Flarum\Extension\Extension;
use Flarum\Extension\ExtensionManager;
use Flarum\Extension\SecurityAdvisoriesFetcher;
use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\DriverInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\unit\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;

class SecurityAdvisoriesFetcherTest extends TestCase
{
    private SettingsRepositoryInterface $settings;

    private bool $canSend = true;

    /** @var array<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = new class implements SettingsRepositoryInterface {
            private array $values = [];

            public function all(): array
            {
                return $this->values;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->values[$key] ?? $default;
            }

            public function set(string $key, mixed $value): void
            {
                $this->values[$key] = $value;
            }

            public function delete(string $keyLike): void
            {
                unset($this->values[$keyLike]);
            }
        };
    }

    private function extension(string $name, string $version, bool $fromPackagist = true): Extension
    {
        $extension = new Extension("/tmp/$name", [
            'name' => $name,
            'notification-url' => $fromPackagist ? 'https://packagist.org/downloads/' : null,
        ]);

        return $extension->setVersion($version);
    }

    private function advisory(string $id, string $affectedVersions, ?string $severity = 'high', string $link = 'https://example.com/advisory'): array
    {
        return [
            'advisoryId' => $id,
            'title' => "Advisory $id",
            'link' => $link,
            'severity' => $severity,
            'affectedVersions' => $affectedVersions,
        ];
    }

    /**
     * @param Extension[] $extensions
     * @param Response[] $responses
     */
    private function fetcher(array $extensions, array $responses = [], ?LoggerInterface $logger = null): RecordingSecurityAdvisoriesFetcher
    {
        $manager = $this->createStub(ExtensionManager::class);
        $manager->method('getExtensions')->willReturn(new Collection($extensions));

        $mail = $this->createStub(DriverInterface::class);
        $mail->method('canSend')->willReturnCallback(fn (): bool => $this->canSend);
        $container = new Container();
        $container->instance(DriverInterface::class, $mail);

        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->requests));

        return new RecordingSecurityAdvisoriesFetcher(
            $manager,
            $this->settings,
            new Client(['handler' => $handler]),
            $this->createStub(Queue::class),
            $this->createStub(TranslatorInterface::class),
            $logger ?? $this->createStub(LoggerInterface::class),
            $container,
        );
    }

    private function response(array $advisories): Response
    {
        return new Response(200, [], json_encode(['advisories' => $advisories]));
    }

    #[Test]
    public function keeps_the_advisories_that_affect_the_installed_version_most_severe_first(): void
    {
        $fetcher = $this->fetcher([$this->extension('acme/foo', 'v1.5.0')], [$this->response(['acme/foo' => [
            $this->advisory('unrated', '<2.0', null),
            $this->advisory('fixed', '<1.5.0'),
            $this->advisory('low', '>=1.0,<1.5.1', 'low'),
            $this->advisory('other-branch', '>=2.0,<2.1|<1.0'),
            $this->advisory('critical', '>=2.0,<2.1|<1.6', 'critical'),
        ]])]);

        $this->assertSame(['critical', 'low', 'unrated'], array_column($fetcher->sync()['advisories'], 'id'));
        $this->assertSame(['critical', 'low', 'unrated'], array_column($fetcher->status()['advisories'], 'id'));
    }

    #[Test]
    public function asks_only_about_flarum_and_packages_from_packagist(): void
    {
        $this->fetcher([
            $this->extension('acme/foo', '1.0.0'),
            $this->extension('acme/private', '1.0.0', false),
        ], [$this->response([])])->sync();

        parse_str((string) $this->requests[0]['request']->getBody(), $body);

        $this->assertSame(['packages' => ['flarum/core', 'acme/foo']], $body);
    }

    #[Test]
    public function an_advisory_is_gone_once_the_package_is_updated(): void
    {
        $this->fetcher([$this->extension('acme/foo', '1.0.0')], [$this->response(['acme/foo' => [$this->advisory('a', '<1.0.1')]])])->sync();

        $this->assertCount(1, $this->fetcher([$this->extension('acme/foo', '1.0.0')])->status()['advisories']);
        $this->assertSame([], $this->fetcher([$this->extension('acme/foo', '1.0.1')])->status()['advisories']);
        $this->assertSame([], $this->fetcher([])->status()['advisories']);
    }

    #[Test]
    public function development_versions_are_neither_looked_up_nor_reported(): void
    {
        $fetcher = $this->fetcher([
            $this->extension('acme/main', 'dev-main'),
            $this->extension('acme/numeric', '1.x-dev'),
        ], [$this->response(['acme/main' => [$this->advisory('a', '*')], 'acme/numeric' => [$this->advisory('b', '<2.0')]])]);

        $this->assertSame([], $fetcher->sync()['advisories']);

        parse_str((string) $this->requests[0]['request']->getBody(), $body);

        $this->assertSame(['packages' => ['flarum/core']], $body);
    }

    #[Test]
    public function a_constraint_that_cannot_be_read_is_not_reported(): void
    {
        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [$this->response(['acme/foo' => [$this->advisory('a', 'not a constraint')]])]);

        $this->assertSame([], $fetcher->sync()['advisories']);
    }

    #[Test]
    public function says_which_packages_were_not_checked(): void
    {
        $extensions = [
            $this->extension('acme/known', '1.0.0'),
            $this->extension('acme/unknown', '1.0.0'),
            $this->extension('acme/private', '1.0.0', false),
            $this->extension('acme/dev', 'dev-main'),
        ];

        $this->assertSame(['checkedAt' => null, 'advisories' => [], 'unchecked' => []], $this->fetcher($extensions)->status());

        $status = $this->fetcher($extensions, [$this->response(['flarum/core' => [], 'acme/known' => []])])->sync();

        $this->assertNotNull($status['checkedAt']);
        $this->assertSame(['acme/unknown', 'acme/private', 'acme/dev'], $status['unchecked']);

        $extensions[0] = $this->extension('acme/known', '0.9.0');
        $extensions[] = $this->extension('acme/new', '1.0.0');

        $this->assertSame(['acme/known', 'acme/unknown', 'acme/private', 'acme/dev', 'acme/new'], $this->fetcher($extensions)->status()['unchecked']);
    }

    #[Test]
    public function a_malformed_advisory_does_not_hide_the_others(): void
    {
        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [$this->response(['acme/foo' => [
            ['advisoryId' => 'a', 'title' => 'No versions'],
            ['advisoryId' => 'b', 'affectedVersions' => '<2'],
            ['title' => ['tag' => 'script']] + $this->advisory('d', '<2'),
            'e',
            $this->advisory('c', '<2'),
        ]])]);

        $this->assertSame(['c'], array_column($fetcher->sync()['advisories'], 'id'));
    }

    #[Test]
    public function only_web_links_are_kept(): void
    {
        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [$this->response(['acme/foo' => [
            $this->advisory('a', '<2', 'high', 'javascript:alert(1)'),
            $this->advisory('b', '<2'),
        ]])]);

        $this->assertSame([null, 'https://example.com/advisory'], array_column($fetcher->sync()['advisories'], 'link'));
    }

    #[Test]
    public function a_failed_fetch_is_logged_and_keeps_the_stored_advisories(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('warning');

        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [
            $this->response(['acme/foo' => [$this->advisory('a', '<2')]]),
            new Response(503),
            new Response(200, [], 'not json'),
        ], $logger);

        $fetcher->sync();

        $this->assertSame('Could not fetch security advisories', explode(':', $this->failure(fn () => $fetcher->sync()))[0]);
        $this->assertSame('Security advisories returned invalid JSON.', $this->failure(fn () => $fetcher->sync()));

        $this->assertSame(['a'], array_column($fetcher->status()['advisories'], 'id'));
    }

    #[Test]
    public function admins_are_notified_about_an_advisory_once(): void
    {
        $a = $this->advisory('a', '<2');
        $b = $this->advisory('b', '<2');
        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [
            $this->response(['acme/foo' => [$a]]),
            $this->response(['acme/foo' => [$a]]),
            $this->response(['acme/foo' => [$a]]),
            $this->response(['acme/foo' => [$a, $b]]),
        ]);

        $fetcher->sync(true);
        $this->assertSame([], $fetcher->notified);

        $this->settings->set(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $fetcher->sync(true);
        $fetcher->sync(true);
        $fetcher->sync(true);

        $this->assertSame([['a'], ['b']], $fetcher->notified);
    }

    #[Test]
    public function a_check_by_hand_notifies_nobody_and_leaves_it_to_the_next_scheduled_one(): void
    {
        $this->settings->set(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $response = $this->response(['acme/foo' => [$this->advisory('a', '<2')]]);
        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [$response, $response]);

        $fetcher->sync();
        $this->assertSame([], $fetcher->notified);

        $fetcher->sync(true);
        $this->assertSame([['a']], $fetcher->notified);
    }

    #[Test]
    public function a_failed_notification_is_retried(): void
    {
        $this->settings->set(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $response = $this->response(['acme/foo' => [$this->advisory('a', '<2')]]);
        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [$response, $response]);
        $fetcher->failNextNotification = true;

        $this->assertSame('mail server unreachable', $this->failure(fn () => $fetcher->sync(true)));

        $fetcher->sync(true);

        $this->assertSame([['a'], ['a']], $fetcher->notified);
    }

    #[Test]
    public function admins_are_notified_once_mail_can_be_sent(): void
    {
        $this->settings->set(SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING, '1');
        $response = $this->response(['acme/foo' => [$this->advisory('a', '<2')]]);
        $fetcher = $this->fetcher([$this->extension('acme/foo', '1.0.0')], [$response, $response]);

        $this->canSend = false;
        $fetcher->sync(true);
        $this->assertSame([], $fetcher->notified);

        $this->canSend = true;
        $fetcher->sync(true);
        $this->assertSame([['a']], $fetcher->notified);
    }

    private function failure(callable $run): ?string
    {
        try {
            $run();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }
}

class RecordingSecurityAdvisoriesFetcher extends SecurityAdvisoriesFetcher
{
    /** @var string[][] */
    public array $notified = [];

    public bool $failNextNotification = false;

    protected function notifyAdmins(array $advisories): bool
    {
        $this->notified[] = array_column($advisories, 'id');

        if ($this->failNextNotification) {
            $this->failNextNotification = false;

            throw new RuntimeException('mail server unreachable');
        }

        return true;
    }
}
