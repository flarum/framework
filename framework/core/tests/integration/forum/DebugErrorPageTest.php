<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Extend;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

class DebugErrorPageTest extends TestCase
{
    #[Test]
    #[DataProvider('frontends')]
    public function unknown_errors_show_the_exception_in_debug_mode(string $frontend, string $path): void
    {
        $this->extend((new Extend\Middleware($frontend))->add(ThrowingMiddleware::class));

        $response = $this->send(
            $this->request('GET', $path, ['authenticatedAs' => 1])->withHeader('Accept', 'text/html')
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringStartsWith(RuntimeException::class.': Thrown by a test', (string) $response->getBody());
    }

    public static function frontends(): array
    {
        return [
            'forum' => ['forum', '/'],
            'admin' => ['admin', '/admin'],
        ];
    }
}

class ThrowingMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        throw new RuntimeException('Thrown by a test');
    }
}
