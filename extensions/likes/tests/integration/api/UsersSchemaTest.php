<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Likes\Tests\integration\api;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class UsersSchemaTest extends TestCase
{
    #[Test]
    public function the_liked_filter_is_described_as_a_post()
    {
        $this->extension('flarum-likes');

        $response = $this->send(
            $this->request('GET', '/api/resource-schemas/users', ['authenticatedAs' => 1])
        );

        $filters = array_column(json_decode((string) $response->getBody(), true)['data']['attributes']['filters'], null, 'key');

        $this->assertSame('relationship', $filters['liked']['kind']);
        $this->assertSame('posts', $filters['liked']['related']);
    }
}
