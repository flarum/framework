<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\middleware;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class FrameAncestorsTest extends TestCase
{
    #[Test]
    public function forum_sends_self_by_default()
    {
        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(["frame-ancestors 'self'"], $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function admin_sends_self_by_default()
    {
        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(["frame-ancestors 'self'"], $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function api_sends_no_frame_ancestors()
    {
        $response = $this->send($this->request('GET', '/api'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Content-Security-Policy'));
    }

    #[Test]
    public function configured_origins_are_allowed_alongside_self()
    {
        $this->config('headers.frameAncestors', ['https://www.example.com', 'https://*.example.org:8443', 'https:']);

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(
            ["frame-ancestors 'self' https://www.example.com https://*.example.org:8443 https:"],
            $response->getHeader('Content-Security-Policy')
        );
    }

    #[Test]
    public function admin_follows_configured_origins()
    {
        $this->config('headers.frameAncestors', ['https://www.example.com']);

        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertEquals(["frame-ancestors 'self' https://www.example.com"], $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function configured_origins_can_be_a_space_separated_string()
    {
        $this->config('headers.frameAncestors', 'https://www.example.com  https://example.net');

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(
            ["frame-ancestors 'self' https://www.example.com https://example.net"],
            $response->getHeader('Content-Security-Policy')
        );
    }

    #[Test]
    public function invalid_configured_entries_are_dropped()
    {
        $this->config('headers.frameAncestors', [
            'https://ok.example.com',
            'https://slash.example.com/',
            'https://h.example.com/page',
            'https://i.example.com/?q=1',
            'https://j.example.com/#frag',
            'https://a.example.com; script-src *',
            'https://b.example.com, https://c.example.com',
            "'unsafe-inline'",
            "https://d.example.com\r\nX-Injected: 1",
            "https://e.example.com\n",
            "https://f.example.com\x01",
            "https://g.example.caf\xc3\xa9",
            42,
        ]);

        $response = $this->send($this->request('GET', '/'));

        $this->assertEquals(["frame-ancestors 'self' https://ok.example.com https://slash.example.com/"], $response->getHeader('Content-Security-Policy'));
    }

    #[Test]
    public function false_sends_no_header()
    {
        $this->config('headers.frameAncestors', false);

        $forum = $this->send($this->request('GET', '/'));
        $admin = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertFalse($forum->hasHeader('Content-Security-Policy'));
        $this->assertFalse($admin->hasHeader('Content-Security-Policy'));
    }
}
