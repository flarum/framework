<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Http;

use Flarum\Foundation\SiteInterface;
use Flarum\Http\Server;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;

class ServerTest extends TestCase
{
    private ?ContainerContract $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    #[Test]
    public function boot_error_is_rethrown_when_logging_it_fails()
    {
        $container = new Container;
        $container->instance(ContainerContract::class, $container);
        $container->bind(LoggerInterface::class, function (): never {
            throw new RuntimeException('Logger failed');
        });
        Container::setInstance($container);

        $bootError = new RuntimeException('Boot failed');
        $site = $this->createStub(SiteInterface::class);
        $site->method('bootApp')->willThrowException($bootError);

        $this->expectOutputString('Flarum encountered a boot error. Details have been logged to the system PHP log file.<br />');

        try {
            (new Server($site))->listen();
        } catch (RuntimeException $e) {
            $this->assertSame($bootError, $e);

            return;
        }

        $this->fail('The boot error was not rethrown.');
    }
}
