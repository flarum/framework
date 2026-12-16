<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\admin;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;

class IndexTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->normalUser()
            ]
        ]);
    }

    public function test_admin_can_access_admin_route(): void
    {
        $response = $this->send(
            $this->request('GET', '/admin', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_user_cannot_access_admin_route(): void
    {
        $response = $this->send(
            $this->request('GET', '/admin', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    /**
     * extensions_enabled can list extensions this codebase doesn't have; admin must not show them as enabled.
     */
    public function test_admin_payload_lists_the_enabled_extensions_not_the_stored_setting(): void
    {
        $this->setting('extensions_enabled', json_encode(['flarum-tags']));

        $response = $this->send(
            $this->request('GET', '/admin', [
                'authenticatedAs' => 1,
            ])
        );

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);
        $payload = json_decode(html_entity_decode($matches[1]), true);

        $this->assertSame([], json_decode($payload['settings']['extensions_enabled'], true));
    }
}
