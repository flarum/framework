<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Foundation;

use Flarum\Foundation\Application;
use Flarum\Foundation\Paths;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\Test;

class ApplicationTest extends TestCase
{
    private ?Container $previousContainer;

    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();

        $this->app = new Application(new Paths([
            'base' => '/var/www/flarum',
            'public' => '/var/www/flarum/public',
            'storage' => '/var/www/flarum/storage',
        ]));

        $this->app->instance('test.log', new \ArrayObject());
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    private function log(): array
    {
        return $this->app->make('test.log')->getArrayCopy();
    }

    #[Test]
    public function it_returns_a_registered_provider_by_class_name_or_instance()
    {
        $provider = $this->app->register(LoggingProvider::class);

        $this->assertSame($provider, $this->app->getProvider(LoggingProvider::class));
        $this->assertSame($provider, $this->app->getProvider(new LoggingProvider($this->app)));
    }

    #[Test]
    public function it_returns_null_for_a_provider_that_is_not_registered()
    {
        $this->assertNull($this->app->getProvider(LoggingProvider::class));
    }

    #[Test]
    public function it_registers_and_boots_a_provider_once()
    {
        $first = $this->app->register(LoggingProvider::class);
        $second = $this->app->register(LoggingProvider::class);
        $third = $this->app->register(new LoggingProvider($this->app));

        $this->app->boot();

        $this->assertSame($first, $second);
        $this->assertSame($first, $third);
        $this->assertSame(['register '.LoggingProvider::class, 'boot '.LoggingProvider::class], $this->log());
    }

    #[Test]
    public function it_does_not_boot_a_provider_again_when_it_is_registered_after_booting()
    {
        $this->app->register(LoggingProvider::class);
        $this->app->boot();
        $this->app->register(LoggingProvider::class);

        $this->assertSame(['register '.LoggingProvider::class, 'boot '.LoggingProvider::class], $this->log());
    }

    #[Test]
    public function it_registers_a_provider_again_when_forced()
    {
        $first = $this->app->register(LoggingProvider::class);
        $second = $this->app->register(LoggingProvider::class, true);

        $this->app->boot();

        $this->assertNotSame($first, $second);
        $this->assertSame($second, $this->app->getProvider(LoggingProvider::class));
        $this->assertSame([
            'register '.LoggingProvider::class,
            'register '.LoggingProvider::class,
            'boot '.LoggingProvider::class,
        ], $this->log());
    }

    #[Test]
    public function it_boots_a_provider_registered_again_by_force_while_another_one_boots()
    {
        $this->app->register(LoggingProvider::class);
        $this->app->register(ForcingProvider::class);

        $this->app->boot();

        $this->assertSame([
            'register '.LoggingProvider::class,
            'boot '.LoggingProvider::class,
            'register '.LoggingProvider::class,
            'boot '.LoggingProvider::class,
        ], $this->log());
    }

    #[Test]
    public function it_registers_a_provider_whose_subclass_is_already_registered()
    {
        $child = $this->app->register(ExtendedLoggingProvider::class);

        $this->assertNull($this->app->getProvider(LoggingProvider::class));

        $parent = $this->app->register(LoggingProvider::class);

        $this->assertSame($parent, $this->app->getProvider(LoggingProvider::class));
        $this->assertSame($child, $this->app->getProvider(ExtendedLoggingProvider::class));
        $this->assertSame([$child, $parent], array_values($this->app->getProviders(LoggingProvider::class)));
        $this->assertSame([
            'register '.ExtendedLoggingProvider::class,
            'register '.LoggingProvider::class,
        ], $this->log());
    }

    #[Test]
    public function it_boots_a_provider_registered_while_another_one_boots()
    {
        $this->app->register(NestedProvider::class);
        $this->app->boot();

        $this->assertSame(['register '.LoggingProvider::class, 'boot '.LoggingProvider::class], $this->log());
    }
}

class LoggingProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make('test.log')->append('register '.static::class);
    }

    public function boot(): void
    {
        $this->app->make('test.log')->append('boot '.static::class);
    }
}

class ExtendedLoggingProvider extends LoggingProvider
{
}

class NestedProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->register(LoggingProvider::class);
    }
}

class ForcingProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->register(LoggingProvider::class, true);
    }
}
