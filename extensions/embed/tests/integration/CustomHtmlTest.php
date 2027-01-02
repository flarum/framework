<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Embed\Tests\integration;

use PHPUnit\Framework\Attributes\Test;

class CustomHtmlTest extends EmbedTestCase
{
    private const string HEADER = '<div id="custom-header">Custom header</div>';
    private const string FOOTER = '<div id="custom-footer">Custom footer</div>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting('custom_header', self::HEADER);
        $this->setting('custom_footer', self::FOOTER);
    }

    #[Test]
    public function embed_leaves_out_the_custom_header_and_footer()
    {
        $response = $this->send($this->request('GET', '/embed/1'));
        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString('id="app"', $body);
        $this->assertStringNotContainsString(self::HEADER, $body);
        $this->assertStringNotContainsString(self::FOOTER, $body);
    }

    #[Test]
    public function discussion_page_keeps_the_custom_header_and_footer()
    {
        $response = $this->send($this->request('GET', '/d/1'));
        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString(self::HEADER, $body);
        $this->assertStringContainsString(self::FOOTER, $body);
    }
}
