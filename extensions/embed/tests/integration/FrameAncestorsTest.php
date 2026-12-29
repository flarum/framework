<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Embed\Tests\integration;

use PHPUnit\Framework\Attributes\Test;

class FrameAncestorsTest extends EmbedTestCase
{
    #[Test]
    public function embed_route_can_be_framed_by_any_site()
    {
        $response = $this->send($this->request('GET', '/embed/1'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Content-Security-Policy'));
        $this->assertFalse($response->hasHeader('X-Frame-Options'));
    }

    #[Test]
    public function embed_route_stays_frameable_when_config_restricts_the_forum()
    {
        $this->config('headers.frameAncestors', ['https://www.example.com']);

        $response = $this->send($this->request('GET', '/embed/1'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Content-Security-Policy'));
        $this->assertFalse($response->hasHeader('X-Frame-Options'));
    }

    #[Test]
    public function discussion_page_keeps_the_forum_policy()
    {
        $response = $this->send($this->request('GET', '/d/1'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(["frame-ancestors 'self'"], $response->getHeader('Content-Security-Policy'));
    }
}
