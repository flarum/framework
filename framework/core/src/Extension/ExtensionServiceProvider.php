<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extension;

use Flarum\Extension\Console\DailySchedule;
use Flarum\Extension\Console\SyncAbandonedExtensionsCommand;
use Flarum\Extension\Console\SyncSecurityAdvisoriesCommand;
use Flarum\Extension\Console\WeeklySchedule;
use Flarum\Extension\Event\Disabling;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Filesystem\Filesystem;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class ExtensionServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(ExtensionManager::class);
        $this->container->alias(ExtensionManager::class, 'flarum.extensions');

        $this->container->singleton(AbandonedExtensionsFetcher::class, function ($container): AbandonedExtensionsFetcher {
            return new AbandonedExtensionsFetcher(
                $container->make(ExtensionManager::class),
                $container->make('flarum.settings'),
                new Client(),
                $container->make(Queue::class),
                $container->make(TranslatorInterface::class),
                $container->make(LoggerInterface::class),
                // A store of its own, so clearing the cache, which every extension update does, keeps it.
                new Repository(new FileStore(new Filesystem(), $container->make(Paths::class)->storage.'/abandoned-extensions')),
            );
        });

        $this->container->singleton(SecurityAdvisoriesFetcher::class, function ($container): SecurityAdvisoriesFetcher {
            return new SecurityAdvisoriesFetcher(
                $container->make(ExtensionManager::class),
                $container->make('flarum.settings'),
                new Client(),
                $container->make(Queue::class),
                $container->make(TranslatorInterface::class),
                $container->make(LoggerInterface::class),
            );
        });

        // Boot extensions when the app is booting. This must be done as a boot
        // listener on the app rather than in the service provider's boot method
        // below, so that extensions have a chance to register things on the
        // container before the core boots up (and starts resolving services).
        $this->container['flarum']->booting(function (Container $container): void {
            /** @var ExtensionManager $manager */
            $manager = $container->make('flarum.extensions');

            $manager->extend($container);
        });

        // Register the abandoned-extensions sync command and its weekly schedule here in
        // register() rather than boot(). The ConsoleServiceProvider consumes the
        // `flarum.console.scheduled` array in its own boot() method, and it is registered
        // before this provider, so appending in boot() would happen too late and the task
        // would never be scheduled.
        $this->container->extend('flarum.console.commands', function (array $commands): array {
            $commands[] = SyncAbandonedExtensionsCommand::class;
            $commands[] = SyncSecurityAdvisoriesCommand::class;

            return $commands;
        });

        $this->container->extend('flarum.console.scheduled', function (array $scheduled, Container $container): array {
            $scheduled[] = [
                'command' => SyncAbandonedExtensionsCommand::class,
                'args' => ['--notify'],
                // Each forum fetches the list at a time of its own, not all at once.
                'callback' => new WeeklySchedule((string) $container->make(Config::class)->url()),
            ];

            $scheduled[] = [
                'command' => SyncSecurityAdvisoriesCommand::class,
                'args' => ['--notify'],
                'callback' => new DailySchedule((string) $container->make(Config::class)->url()),
            ];

            return $scheduled;
        });
    }

    public function boot(Dispatcher $events, SettingsRepositoryInterface $settings): void
    {
        BisectState::setSettings($settings);

        $events->listen(
            Disabling::class,
            DefaultLanguagePackGuard::class
        );
    }
}
