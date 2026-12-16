<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extenders;

use Flarum\Extend;
use Flarum\Testing\integration\TestCase;
use InvalidArgumentException;
use Laminas\Diactoros\Response\HtmlResponse;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class FrameAncestorsTest extends TestCase
{
    #[Test]
    public function route_policy_replaces_the_default()
    {
        $this->extend(
            (new Extend\Routes('forum'))->get('/framed', 'framed', PlainRoute::class),
            (new Extend\FrameAncestors('forum'))->route('framed', '*')
        );

        $framed = $this->send($this->request('GET', '/framed'));
        $index = $this->send($this->request('GET', '/'));

        $this->assertEquals(['frame-ancestors *'], $framed->getHeader('Content-Security-Policy'));
        $this->assertEquals(["frame-ancestors 'self'"], $index->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function forum_route_policy_does_not_reach_admin_route_of_the_same_name()
    {
        $this->extend(
            (new Extend\FrameAncestors('forum'))->route('index', '*')
        );

        $forum = $this->send($this->request('GET', '/all'));
        $home = $this->send($this->request('GET', '/'));
        $admin = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertEquals(['frame-ancestors *'], $forum->getHeader('Content-Security-Policy'));
        $this->assertEquals(['frame-ancestors *'], $home->getHeader('Content-Security-Policy'));
        $this->assertEquals(["frame-ancestors 'self'"], $admin->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function admin_route_policy_applies_to_admin_only()
    {
        $this->extend(
            (new Extend\FrameAncestors('admin'))->route('index', "'none'")
        );

        $forum = $this->send($this->request('GET', '/all'));
        $admin = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertEquals(["frame-ancestors 'self'"], $forum->getHeader('Content-Security-Policy'));
        $this->assertEquals(["frame-ancestors 'none'"], $admin->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function homepage_inherits_the_policy_of_the_route_it_shows()
    {
        $this->setting('default_route', '/framed');

        $this->extend(
            (new Extend\Routes('forum'))->get('/framed', 'framed', PlainRoute::class),
            (new Extend\FrameAncestors('forum'))->route('framed', "'none'")
        );

        $home = $this->send($this->request('GET', '/'));

        $this->assertEquals('<p>framed</p>', (string) $home->getBody());
        $this->assertEquals(["frame-ancestors 'none'"], $home->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function config_false_also_turns_off_route_policies()
    {
        $this->config('headers.frameAncestors', false);

        $this->extend(
            (new Extend\Routes('forum'))->get('/framed', 'framed', PlainRoute::class),
            (new Extend\FrameAncestors('forum'))->route('framed', "'none'")
        );

        $response = $this->send($this->request('GET', '/framed'));

        $this->assertFalse($response->hasHeader('Content-Security-Policy'));
    }

    #[Test]
    public function explicit_default_route_policy_is_kept()
    {
        $this->extend(
            (new Extend\FrameAncestors('forum'))
                ->route('index', '*')
                ->route('default', "'none'")
        );

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(["frame-ancestors 'none'"], $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function homepage_falls_back_to_the_index_policy_when_its_route_is_gone()
    {
        $this->setting('default_route', '/removed');

        $this->extend(
            (new Extend\FrameAncestors('forum'))->route('index', "'none'")
        );

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(["frame-ancestors 'none'"], $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function other_frontends_are_refused()
    {
        $this->expectException(InvalidArgumentException::class);

        new Extend\FrameAncestors('api');
    }

    #[Test]
    public function empty_or_multiline_sources_are_refused()
    {
        foreach (['', '  ', "https://a.example\nX: 1"] as $sources) {
            try {
                (new Extend\FrameAncestors('forum'))->route('framed', $sources);
                $this->fail('Accepted '.json_encode($sources));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function route_policy_false_sends_no_header()
    {
        $this->extend(
            (new Extend\Routes('forum'))->get('/framed', 'framed', PlainRoute::class),
            (new Extend\FrameAncestors('forum'))->route('framed', false)
        );

        $response = $this->send($this->request('GET', '/framed'));

        $this->assertFalse($response->hasHeader('Content-Security-Policy'));
    }

    #[Test]
    public function frame_ancestors_set_by_the_handler_is_kept()
    {
        $this->extend(
            (new Extend\Routes('forum'))->get('/own', 'own', OwnFrameAncestorsRoute::class)
        );

        $response = $this->send($this->request('GET', '/own'));

        $this->assertEquals(["default-src 'self'; frame-ancestors 'none'"], $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function x_frame_options_set_by_the_handler_is_kept()
    {
        $this->extend(
            (new Extend\Routes('forum'))->get('/xfo', 'xfo', XFrameOptionsRoute::class)
        );

        $response = $this->send($this->request('GET', '/xfo'));

        $this->assertEquals(['DENY'], $response->getHeader('X-Frame-Options'));
        $this->assertFalse($response->hasHeader('Content-Security-Policy'));
    }

    #[Test]
    public function other_csp_set_by_the_handler_is_kept_alongside()
    {
        $this->extend(
            (new Extend\Routes('forum'))->get('/other', 'other', OtherCspRoute::class)
        );

        $response = $this->send($this->request('GET', '/other'));

        $this->assertEquals(
            ["script-src 'self'", "frame-ancestors 'self'"],
            $response->getHeader('Content-Security-Policy')
        );
    }
}

class PlainRoute implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new HtmlResponse('<p>framed</p>');
    }
}

class OwnFrameAncestorsRoute implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new HtmlResponse('<p>own</p>'))
            ->withHeader('Content-Security-Policy', "default-src 'self'; frame-ancestors 'none'");
    }
}

class XFrameOptionsRoute implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new HtmlResponse('<p>xfo</p>'))->withHeader('X-Frame-Options', 'DENY');
    }
}

class OtherCspRoute implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new HtmlResponse('<p>other</p>'))
            ->withHeader('Content-Security-Policy', "script-src 'self'");
    }
}
