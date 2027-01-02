<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Extend;

use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Realtime\Extend\Realtime as RealtimeExtender;
use Flarum\Realtime\Push\RealtimeRegistry;
use Flarum\Realtime\Websocket\Api\ChannelRegistry;
use Flarum\Realtime\Websocket\Settings;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RealtimeExtenderTest extends TestCase
{
    private RealtimeRegistry $registry;
    private ChannelRegistry $channels;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new RealtimeRegistry();
        $this->channels = new ChannelRegistry(new NullLogger());
    }

    /**
     * Runs the extender against a fake container that immediately calls the
     * afterResolving callbacks for Settings, RealtimeRegistry and ChannelRegistry.
     */
    private function runExtender(RealtimeExtender $extender, array $instances = [], ?Settings $settings = null): void
    {
        $settings ??= $this->createStub(Settings::class);

        $container = $this->createMock(Container::class);

        $registry = $this->registry;
        $channels = $this->channels;

        $container
            ->method('afterResolving')
            ->willReturnCallback(function (string $abstract, callable $callback) use ($settings, $registry, $channels): void {
                if ($abstract === Settings::class) {
                    $callback($settings);
                }

                if ($abstract === RealtimeRegistry::class) {
                    $callback($registry);
                }

                if ($abstract === ChannelRegistry::class) {
                    $callback($channels);
                }
            });

        $container
            ->method('make')
            ->willReturnCallback(fn (string $abstract): object => $instances[$abstract]);

        $extender->extend($container);
    }

    #[Test]
    public function broadcast_model_event_registers_with_registry(): void
    {
        $getModel = fn ($e) => $e->post;
        $getActor = fn ($e) => $e->user;

        $extender = (new RealtimeExtender())
            ->broadcastModelEvent(
                ['EventA', 'EventB'],
                $getModel,
                $getActor,
                'testMutation'
            );

        $this->runExtender($extender);

        $events = $this->registry->getModelEvents();

        $this->assertCount(1, $events);
        $this->assertSame(['EventA', 'EventB'], $events[0]['events']);
        $this->assertSame($getModel, $events[0]['getModel']);
        $this->assertSame($getActor, $events[0]['getActor']);
        $this->assertSame('testMutation', $events[0]['eventName']);
    }

    #[Test]
    public function broadcast_model_event_accepts_a_single_event_string(): void
    {
        $extender = (new RealtimeExtender())
            ->broadcastModelEvent('SingleEvent', fn ($e) => $e);

        $this->runExtender($extender);

        $this->assertSame(['SingleEvent'], $this->registry->getModelEvents()[0]['events']);
    }

    #[Test]
    public function broadcast_dialog_event_registers_with_registry(): void
    {
        $getMessage = fn ($e) => $e->message;

        $extender = (new RealtimeExtender())
            ->broadcastDialogEvent('DialogEvent', $getMessage);

        $this->runExtender($extender);

        $events = $this->registry->getDialogEvents();

        $this->assertCount(1, $events);
        $this->assertSame(['DialogEvent'], $events[0]['events']);
        $this->assertSame($getMessage, $events[0]['getMessage']);
    }

    #[Test]
    public function broadcast_dialog_removal_registers_with_registry(): void
    {
        $getRemoval = fn ($e): array => ['id' => 1, 'dialogId' => 2, 'dialogDeleted' => false, 'userIds' => [3]];

        $extender = (new RealtimeExtender())
            ->broadcastDialogRemoval('DialogRemoval', $getRemoval);

        $this->runExtender($extender);

        $removals = $this->registry->getDialogRemovals();

        $this->assertCount(1, $removals);
        $this->assertSame(['DialogRemoval'], $removals[0]['events']);
        $this->assertSame($getRemoval, $removals[0]['getRemoval']);
    }

    #[Test]
    public function broadcast_to_users_registers_with_registry(): void
    {
        $getPayloads = fn ($e): array => [3 => ['dialogId' => '2']];

        $extender = (new RealtimeExtender())
            ->broadcastToUsers(['UserRead', 'UserReadAgain'], $getPayloads);

        $this->runExtender($extender);

        $broadcasts = $this->registry->getUserBroadcasts();

        $this->assertCount(1, $broadcasts);
        $this->assertSame(['UserRead', 'UserReadAgain'], $broadcasts[0]['events']);
        $this->assertSame($getPayloads, $broadcasts[0]['getPayloads']);
    }

    #[Test]
    public function broadcast_flag_event_registers_with_registry(): void
    {
        $getDiscussion = fn ($e) => $e->flag->post->discussion;

        $extender = (new RealtimeExtender())
            ->broadcastFlagEvent(['FlagCreated', 'FlagDeleting'], $getDiscussion, 'flagged');

        $this->runExtender($extender);

        $events = $this->registry->getFlagEvents();

        $this->assertCount(1, $events);
        $this->assertSame(['FlagCreated', 'FlagDeleting'], $events[0]['events']);
        $this->assertSame($getDiscussion, $events[0]['getDiscussion']);
        $this->assertSame('flagged', $events[0]['eventName']);
    }

    #[Test]
    public function register_model_endpoint_registers_with_registry(): void
    {
        $extender = (new RealtimeExtender())
            ->registerModelEndpoint(Dialog::class, 'dialogs')
            ->registerModelEndpoint(DialogMessage::class, 'dialog-messages');

        $this->runExtender($extender);

        $endpoints = $this->registry->getModelEndpoints();

        $this->assertSame('dialogs', $endpoints[Dialog::class]);
        $this->assertSame('dialog-messages', $endpoints[DialogMessage::class]);
    }

    #[Test]
    public function private_channel_registers_with_the_channel_registry(): void
    {
        $extender = (new RealtimeExtender())
            ->privateChannel('acme-readers', fn (User $actor, int $id): bool => $id === 1);

        $this->runExtender($extender);

        $this->assertTrue($this->channels->authorizePrivate('acme-readers', new User, 1));
        $this->assertFalse($this->channels->authorizePrivate('acme-readers', new User, 2));
    }

    #[Test]
    public function presence_channel_registers_with_the_channel_registry(): void
    {
        $extender = (new RealtimeExtender())
            ->presenceChannel('acme-readers', fn (User $actor, ?int $id): array => ['scopedTo' => $id]);

        $this->runExtender($extender);

        $this->assertSame(
            ['scopedTo' => 5],
            $this->channels->authorizePresence('acme-readers', new User, 5)
        );
    }

    #[Test]
    public function extender_can_be_chained(): void
    {
        $extender = (new RealtimeExtender())
            ->broadcastModelEvent('EventA', fn ($e) => $e, null, 'nameA')
            ->broadcastModelEvent('EventB', fn ($e) => $e, null, 'nameB')
            ->broadcastDialogEvent('DialogEvent', fn ($e) => $e->message)
            ->broadcastFlagEvent('FlagEvent', fn ($e) => $e->discussion, 'flagged')
            ->registerModelEndpoint('MyModel', 'my-models')
            ->privateChannel('acme-readers', fn (): bool => true)
            ->presenceChannel('acme-readers', fn (): array => ['ok' => true]);

        $this->runExtender($extender);

        $this->assertCount(2, $this->registry->getModelEvents());
        $this->assertCount(1, $this->registry->getDialogEvents());
        $this->assertCount(1, $this->registry->getFlagEvents());
        $this->assertCount(1, $this->registry->getModelEndpoints());
        $this->assertTrue($this->channels->authorizePrivate('acme-readers', new User, 1));
        $this->assertSame(['ok' => true], $this->channels->authorizePresence('acme-readers', new User, 1));
    }

    #[Test]
    public function the_same_subject_twice_is_refused(): void
    {
        $this->runExtender(
            (new RealtimeExtender())
                ->privateChannel('acme', fn (): bool => true)
                ->privateChannel('acme', fn (): bool => true)
                ->privateChannel('other', fn (): bool => true)
        );
        $this->runExtender((new RealtimeExtender())->privateChannel('shared', fn (): bool => true));
        $this->runExtender((new RealtimeExtender())->privateChannel('shared', fn (): bool => true));

        $this->assertFalse($this->channels->authorizePrivate('acme', new User, 1));
        $this->assertFalse($this->channels->authorizePrivate('shared', new User, 1));
        $this->assertTrue($this->channels->authorizePrivate('other', new User, 1));
    }

    #[Test]
    #[DataProvider('unusableSubjects')]
    public function a_subject_the_endpoint_would_never_match_throws(string $subject): void
    {
        foreach (['privateChannel', 'presenceChannel'] as $method) {
            try {
                (new RealtimeExtender())->$method($subject, fn (): bool => true);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("\"$subject\"", $e->getMessage());

                continue;
            }

            $this->fail("$method() accepted it.");
        }
    }

    public static function unusableSubjects(): array
    {
        return [
            'an underscore' => ['acme_readers'],
            'a dot' => ['acme.readers'],
            'a leading digit' => ['2fa'],
            'an id' => ['acme=1'],
            'a trailing newline' => ["acme\n"],
            'empty' => [''],
            "Pusher's own prefix" => ['encrypted-acme'],
        ];
    }

    #[Test]
    public function client_events_are_opt_in(): void
    {
        $this->runExtender(
            (new RealtimeExtender())
                ->privateChannel('acme', fn (): bool => true)
                ->presenceChannel('acme', fn (): array => ['ok' => true])
                ->privateChannel('acme-chat', fn (): bool => true, clientEvents: true)
                ->presenceChannel('acme-chat', fn (): array => ['ok' => true], clientEvents: true)
        );

        $this->assertFalse($this->channels->relaysClientEvents('private-acme=1'));
        $this->assertFalse($this->channels->relaysClientEvents('presence-acme=1'));
        $this->assertTrue($this->channels->relaysClientEvents('private-acme-chat=1'));
        $this->assertTrue($this->channels->relaysClientEvents('presence-acme-chat=1'));
    }

    #[Test]
    public function a_malformed_callback_fails_its_own_channel_only(): void
    {
        $this->runExtender(
            (new RealtimeExtender())
                ->privateChannel('acme', [new \stdClass, 'misspelled'])
                ->privateChannel('other', fn (): bool => true)
        );

        $this->assertTrue($this->channels->authorizePrivate('other', new User, 1));

        $this->expectException(\Throwable::class);

        $this->channels->authorizePrivate('acme', new User, 1);
    }

    /**
     * As when the class extends one from an extension that isn't installed.
     */
    #[Test]
    public function a_callback_class_that_cannot_be_loaded_fails_its_own_channel_only(): void
    {
        $loader = function (string $class): void {
            if ($class === 'AcmeUnloadable') {
                throw new \Error('Class "Missing" not found');
            }
        };

        spl_autoload_register($loader);

        try {
            $this->runExtender(
                (new RealtimeExtender())
                    ->privateChannel('acme', ['AcmeUnloadable', 'allow'])
                    ->privateChannel('acme-static', 'AcmeUnloadable::allow')
                    ->privateChannel('other', fn (): bool => true)
            );

            $this->assertTrue($this->channels->authorizePrivate('other', new User, 1));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /**
     * Realtime registers its own channels with an extender that configures nothing,
     * and may well be loaded after an extension that does.
     */
    #[Test]
    public function an_extender_without_configuration_leaves_the_servers_alone(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->expects($this->once())->method('use')->with(['max-connections' => 7]);

        $this->runExtender((new RealtimeExtender())->maxConnections(7), settings: $settings);
        $this->runExtender((new RealtimeExtender())->privateChannel('acme', fn (): bool => true), settings: $settings);
    }

    #[Test]
    public function a_forum_wide_channel_is_registered_without_an_id(): void
    {
        $extender = (new RealtimeExtender())
            ->privateChannel('acme-feed', fn (): bool => true, scoped: false)
            ->presenceChannel('acme-room', fn (): array => ['ok' => true], scoped: false);

        $this->runExtender($extender);

        $this->assertTrue($this->channels->authorizePrivate('acme-feed', new User, null));
        $this->assertFalse($this->channels->authorizePrivate('acme-feed', new User, 1));
        $this->assertSame(['ok' => true], $this->channels->authorizePresence('acme-room', new User, null));
        $this->assertNull($this->channels->authorizePresence('acme-room', new User, 1));
    }

    #[Test]
    public function a_class_method_pair_is_resolved_through_the_container(): void
    {
        $instance = new class {
            public function allow(User $actor, int $id): bool
            {
                return $id === 7;
            }

            public function __invoke(User $actor, int $id): bool
            {
                return $id === 8;
            }
        };

        $extender = (new RealtimeExtender())
            ->privateChannel('acme-method', ['AcmeChannels', 'allow'])
            ->privateChannel('acme-invokable', 'AcmeChannels');

        $this->runExtender($extender, ['AcmeChannels' => $instance]);

        $this->assertTrue($this->channels->authorizePrivate('acme-method', new User, 7));
        $this->assertFalse($this->channels->authorizePrivate('acme-method', new User, 8));
        $this->assertTrue($this->channels->authorizePrivate('acme-invokable', new User, 8));
    }

    #[Test]
    public function daemon_url_throws_on_path(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new RealtimeExtender())->daemonUrl('https://example.com/some/path');
    }
}
