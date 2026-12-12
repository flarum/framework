<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Embed\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class FrameAncestorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-embed');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Embedded', 'user_id' => 1, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'comment_count' => 1, 'first_post_id' => 1, 'last_post_number' => 1, 'is_private' => false],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>', 'created_at' => Carbon::now(), 'number' => 1],
            ],
        ]);
    }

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
