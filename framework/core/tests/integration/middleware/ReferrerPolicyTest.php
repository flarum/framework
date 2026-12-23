<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\middleware;

use Flarum\Extend;
use Flarum\Testing\integration\TestCase;
use Laminas\Diactoros\Response\HtmlResponse;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ReferrerPolicyTest extends TestCase
{
    #[Test]
    public function has_referer_header()
    {
        $response = $this->send(
            $this->request('GET', '/')
        );
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayHasKey('Referrer-Policy', $response->getHeaders());
    }

    #[Test]
    public function has_default_referer_policy()
    {
        $response = $this->send(
            $this->request('GET', '/')
        );
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('same-origin', $response->getHeader('Referrer-Policy')[0]);
    }

    #[Test]
    public function referrer_policy_set_by_the_route_is_kept()
    {
        $this->extend(
            (new Extend\Routes('forum'))->get('/no-referrer', 'no-referrer', NoReferrerRoute::class)
        );

        $response = $this->send(
            $this->request('GET', '/no-referrer')
        );
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['no-referrer'], $response->getHeader('Referrer-Policy'));
    }
}

class NoReferrerRoute implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new HtmlResponse('test', 200, ['Referrer-Policy' => 'no-referrer']);
    }
}
