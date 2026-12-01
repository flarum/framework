<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;

class AdminPayloadTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');
    }

    #[Test]
    public function the_app_secret_is_not_sent_to_the_admin_frontend(): void
    {
        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $secret = $this->app()->getContainer()->make(ConnectionInterface::class)
            ->table('settings')->where('key', 'flarum-realtime.app-secret')->value('value');
        $body = $response->getBody()->getContents();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $this->assertStringNotContainsString($secret, $body);
        $this->assertStringNotContainsString('flarum-realtime.app-secret', $body);
    }
}
