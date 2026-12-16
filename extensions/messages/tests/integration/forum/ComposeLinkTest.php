<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\forum;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ComposeLinkTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function the_link_loads_for_a_member(): void
    {
        $response = $this->send(
            $this->request('GET', '/messages/compose', ['authenticatedAs' => 2])
                ->withQueryParams(['to' => 'admin', 'content' => 'Hello'])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function the_link_loads_for_a_guest(): void
    {
        $response = $this->send(
            $this->request('GET', '/messages/compose')->withQueryParams(['to' => 'admin'])
        );

        $this->assertEquals(200, $response->getStatusCode());
    }
}
