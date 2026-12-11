<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Flarum\Extend;
use Flarum\Http\Middleware\ResolveRoute;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class MiddlewareTest extends TestCase
{
    // This adds the first custom middleware for test that require a middleware to already exist
    private function add_first_middleware()
    {
        $this->extend(
            (new Extend\Middleware('forum'))->add(FirstTestMiddleware::class)
        );
    }

    #[Test]
    public function custom_header_is_not_present_by_default()
    {
        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('X-First-Test-Middleware', $response->getHeaders());
    }

    #[Test]
    public function can_add_middleware()
    {
        $this->extend(
            (new Extend\Middleware('forum'))->add(FirstTestMiddleware::class)
        );

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayHasKey('X-First-Test-Middleware', $response->getHeaders());
    }

    #[Test]
    public function can_replace_middleware()
    {
        $this->add_first_middleware();
        $this->extend(
            (new Extend\Middleware('forum'))->replace(FirstTestMiddleware::class, SecondTestMiddleware::class)
        );

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('X-First-Test-Middleware', $response->getHeaders());
        $this->assertArrayHasKey('X-Second-Test-Middleware', $response->getHeaders());
    }

    #[Test]
    public function can_remove_middleware()
    {
        $this->add_first_middleware();
        $this->extend(
            (new Extend\Middleware('forum'))->remove(FirstTestMiddleware::class)
        );

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('X-First-Test-Middleware', $response->getHeaders());
    }

    #[Test]
    public function can_insert_before_middleware()
    {
        $this->add_first_middleware();
        $this->extend(
            (new Extend\Middleware('forum'))->insertBefore(FirstTestMiddleware::class, SecondTestMiddleware::class)
        );

        $response = $this->send($this->request('GET', '/'));
        $headers = $response->getHeaders();
        $newMiddlewarePosition = array_search('X-Second-Test-Middleware', array_keys($headers));
        $originalMiddlewarePosition = array_search('X-First-Test-Middleware', array_keys($headers));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertLessThan($newMiddlewarePosition, $originalMiddlewarePosition);
    }

    #[Test]
    public function can_insert_after_middleware()
    {
        $this->add_first_middleware();
        $this->extend(
            (new Extend\Middleware('forum'))->insertAfter(FirstTestMiddleware::class, SecondTestMiddleware::class)
        );

        $response = $this->send($this->request('GET', '/'));
        $headers = $response->getHeaders();
        $newMiddlewarePosition = array_search('X-Second-Test-Middleware', array_keys($headers));
        $originalMiddlewarePosition = array_search('X-First-Test-Middleware', array_keys($headers));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertGreaterThan($newMiddlewarePosition, $originalMiddlewarePosition);
    }

    #[Test]
    public function can_insert_relative_to_a_core_middleware_registered_under_a_binding()
    {
        $this->extend(
            (new Extend\Middleware('forum'))
                ->insertBefore(ResolveRoute::class, RouteNameMiddleware::class)
                ->insertAfter(ResolveRoute::class, SecondRouteNameMiddleware::class)
        );

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('none', $response->getHeaderLine('X-Route-Before'));
        $this->assertEquals('default', $response->getHeaderLine('X-Route-After'));
    }
}

class RouteNameMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('X-Route-Before', $request->getAttribute('routeName') ?? 'none');
    }
}

class SecondRouteNameMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('X-Route-After', $request->getAttribute('routeName') ?? 'none');
    }
}

class FirstTestMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        return $response->withAddedHeader('X-First-Test-Middleware', 'This is a test!');
    }
}

class SecondTestMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        return $response->withAddedHeader('X-Second-Test-Middleware', 'This is another test!');
    }
}
