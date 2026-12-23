<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\admin;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class StreamingWarningPayloadTest extends TestCase
{
    protected function payload(): array
    {
        $response = $this->send(
            $this->request('GET', '/admin', ['authenticatedAs' => 1])
        );

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);

        $this->assertNotEmpty($matches, 'The admin page carried no JSON payload.');

        return json_decode(html_entity_decode($matches[1]), true);
    }

    #[Test]
    public function the_warning_is_enabled_by_default()
    {
        $this->assertFalse($this->payload()['streamingWarningDisabled']);
    }

    #[Test]
    public function it_can_be_disabled_in_the_config()
    {
        $this->config('streaming_warning', ['disabled' => true]);

        $this->assertTrue($this->payload()['streamingWarningDisabled']);
    }
}
