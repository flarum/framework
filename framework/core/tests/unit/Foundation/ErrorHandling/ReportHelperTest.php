<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Foundation\ErrorHandling;

use Flarum\Foundation\ErrorHandling\Registry;
use Flarum\Foundation\ErrorHandling\Reporter;
use Flarum\Testing\unit\TestCase;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

class ReportHelperTest extends TestCase
{
    private Container $previous;

    /**
     * @var Throwable[]
     */
    private array $reported = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous = Container::getInstance();

        $reporter = $this->createStub(Reporter::class);
        $reporter->method('report')->willReturnCallback(function (Throwable $error): void {
            $this->reported[] = $error;
        });

        $container = new Container();
        $container->instance(Registry::class, new Registry(['permission_denied' => 403], [], []));
        $container->instance('test.reporter', $reporter);
        $container->tag('test.reporter', Reporter::class);

        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);

        parent::tearDown();
    }

    #[Test]
    public function unknown_errors_are_reported(): void
    {
        $error = new RuntimeException('Broken');

        report($error);

        $this->assertSame([$error], $this->reported);
    }

    #[Test]
    public function errors_flarum_handles_are_not_reported(): void
    {
        report(new PermissionDeniedException());

        $this->assertSame([], $this->reported);
    }
}
