<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager;

use Flarum\Extension\AbandonedExtensionsFetcher;
use Flarum\ExtensionManager\Discover\AbandonedList;
use Flarum\ExtensionManager\Discover\Cache;
use Flarum\ExtensionManager\Discover\Packagist;
use Flarum\ExtensionManager\Host\AfterResponse;
use Flarum\ExtensionManager\Host\Capability;
use Flarum\ExtensionManager\Host\HostChecks;
use Flarum\ExtensionManager\Host\PhpBinary;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Run\Continuation;
use Flarum\ExtensionManager\Run\Drivers;
use Flarum\ExtensionManager\Run\RunAnnouncer;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\StepsFactory;
use Flarum\ExtensionManager\Work\ComposerStepsFactory;
use Flarum\ExtensionManager\Work\UpdateCheck;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Flarum\Foundation\Event\ApplicationBooted;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Queue\Factory as QueueFactory;

class ExtensionManagerServiceProvider extends AbstractServiceProvider
{
    /** The controllers and commands the container builds that take the HTTP client. */
    public const NEEDS_HTTP = [
        Api\Controller\ReleaseNotesController::class,
        Api\Controller\StartController::class,
        Console\UpdateCommand::class,
    ];

    public function register(): void
    {
        /*
         * A CLI update asking the web server to drop its compiled code; see
         * Opcache::requestWebReset(). bootstrap/web-reset.php takes it before any
         * extension boots; this covers a site whose storage is not where that
         * file looks, and is not a second stat everywhere else.
         */
        if (PHP_SAPI !== 'cli') {
            $storage = $this->container->make(Paths::class)->storage;

            if (! defined('FLARUM_EXTENSION_MANAGER_EARLY_STORAGE') || $storage !== FLARUM_EXTENSION_MANAGER_EARLY_STORAGE) {
                \Flarum\ExtensionManager\Host\Opcache::honourWebReset($storage);
            }
        }

        /*
         * One HTTP client for everything this extension asks of Packagist,
         * GitHub, protected repositories and the site itself, given only to
         * its own classes: Flarum binds no client of its own, and this must
         * not become one for every other extension.
         */
        $this->container->singleton('flarum-extension-manager.http', fn (): Client => new Client());

        $this->container
            ->when(self::NEEDS_HTTP)
            ->needs(ClientInterface::class)
            ->give(fn ($container) => $container->make('flarum-extension-manager.http'));

        // Added to with Extend\ExtensionManager.
        $this->container->singleton('flarum-extension-manager.host-checks', fn (): array => []);
        $this->container->singleton('flarum-extension-manager.after-update', fn (): array => []);
        $this->container->singleton('flarum-extension-manager.categories', fn (): array => Packagist::CATEGORIES);

        $this->container->when(Console\AfterUpdateCommand::class)
            ->needs('$commands')
            ->give(fn ($container): array => $container->make('flarum-extension-manager.after-update'));

        $this->container->bind(HostChecks::class, fn ($container): HostChecks => new HostChecks(
            $container->make(TranslatorInterface::class),
            $container,
            $container->make('flarum-extension-manager.host-checks'),
        ));

        $this->container->bind(Capability::class, function ($container): Capability {
            $translator = $container->make(TranslatorInterface::class);
            $paths = $container->make(Paths::class);

            return new Capability($translator, $paths->base, PhpBinary::forStorage($translator, $paths->storage), $paths->storage.'/.composer');
        });

        $this->container->bind(UpdateCheck::class, fn ($container): UpdateCheck => new UpdateCheck(
            StorageDir::of($container->make(Paths::class)->storage).'/updates.json',
            $container->make('flarum-extension-manager.http'),
        ));

        // Fetches the abandoned list when it is out of date.
        $this->container->bind(Packagist::class, fn ($container): Packagist => new Packagist(
            $container->make(TranslatorInterface::class),
            new Cache(StorageDir::of($container->make(Paths::class)->storage).'/packagist'),
            $container->make('flarum-extension-manager.http'),
            AbandonedList::fromCore($container->make(AbandonedExtensionsFetcher::class)),
            $container->make('flarum-extension-manager.categories'),
        ));

        $this->container->singleton(RunStore::class, function ($container): RunStore {
            /*
             * Under storage/, which is already writable, already excluded from
             * the web root, and already backed up with the rest of the site. A
             * run's state is not secret but it is not public either.
             */
            $paths = $container->make(Paths::class);

            return new RunStore($container->make(TranslatorInterface::class), StorageDir::of($paths->storage).'/runs', $paths->vendor, $paths->base);
        });

        $this->container->singleton(Drivers::class, function ($container): Drivers {
            return new Drivers(
                $container->make(TranslatorInterface::class),
                $container->make(QueueFactory::class),
                $container->make(Dispatcher::class)
            );
        });

        /*
         * Bound as a FACTORY, never as the work for "the current run".
         *
         * The obvious binding — ask the store for the latest run and build the
         * work around it — is correct under PHP-FPM and wrong in a queue worker,
         * which is a long-lived process where a singleton outlives the job that
         * created it. That worker would carry the finished run's staging
         * directory and journal into the next run, and a journal that disagrees
         * with what happened is a rollback that restores the wrong files.
         *
         * Handing the id in at step() time removes the question entirely.
         */
        $this->container->singleton(StepsFactory::class, function ($container): ComposerStepsFactory {
            /*
             * Config is REQUIRED here, and this line is why.
             *
             * It used to be optional with a null default and this binding did
             * not pass it — so `siteUrl()` returned '' on every install, and
             * every run reported "No site address is configured, so this update
             * will not be judged by whether the site answers." The health check
             * and the automatic rollback-when-the-site-breaks were therefore
             * never once exercised, on any forum, since the day they were
             * written. Nothing errored; the feature simply was not there.
             */
            return new ComposerStepsFactory(
                $container->make(TranslatorInterface::class),
                $container->make(Paths::class),
                $container->make(Config::class),
                $container->make('flarum-extension-manager.http'),
                // Not fetched: the plan is made after Composer rewrote the manifests, where waiting on GitHub is a risk.
                fn (): AbandonedList => AbandonedList::fromCore($container->make(AbandonedExtensionsFetcher::class), fetch: false)
            );
        });

        /*
         * The lock directory is what stops two drivers doing the same item.
         * On a forum with a queue, the admin page polling and a worker WILL run
         * at once — without this they both read the same index and a package is
         * applied twice.
         */
        $this->container->singleton(StepRunner::class, function ($container): StepRunner {
            $storage = $container->make(Paths::class)->storage;

            return new StepRunner(
                $container->make(TranslatorInterface::class),
                $container->make(RunStore::class),
                $container->make(StepsFactory::class),
                fn (): int => time(),
                StorageDir::of($storage).'/locks'
            );
        });
    }

    /** What waits for a web request: a run that ended to announce, one nobody drives to carry on. A stat for each otherwise. */
    public function boot(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $runs = StorageDir::of($this->container->make(Paths::class)->storage).'/runs';

        $this->announceEnds($runs);

        if (AfterResponse::canFinishEarly() && ($id = Continuation::due($runs, time())) !== null) {
            $this->container->make(Continuation::class)->afterResponse($id, $runs);
        }
    }

    protected function announceEnds(string $runs): void
    {
        // Once everybody listens: a forum that fails to boot has nobody to tell.
        $this->container->make(Events::class)->listen(ApplicationBooted::class, function () use ($runs): void {
            // Only the one seen here: this request may undo it, and then has files of both versions loaded.
            if (($ended = RunStore::ended($runs)) !== null && is_writable($runs)) {
                AfterResponse::run(fn () => $this->container->make(RunAnnouncer::class)->announceEnded($ended));
            }
        });
    }
}
