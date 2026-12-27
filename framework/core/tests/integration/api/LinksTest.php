<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The API is routed under its own path, which is stripped from the request
 * before it reaches the endpoints. The links of a document still have to
 * point to the API.
 */
class LinksTest extends TestCase
{
    #[Test]
    public function pagination_links_point_to_the_api(): void
    {
        $body = $this->listGroups('/api/groups', ['page' => ['limit' => '1', 'offset' => '1']]);

        $this->assertSame('http://localhost/api/groups?page%5Blimit%5D=1', $body['links']['first']);
        $this->assertSame('http://localhost/api/groups?page%5Blimit%5D=1', $body['links']['prev']);
        $this->assertSame('http://localhost/api/groups?page%5Blimit%5D=1&page%5Boffset%5D=2', $body['links']['next']);
        $this->assertSame('http://localhost/api/groups?page%5Blimit%5D=1&page%5Boffset%5D=3', $body['links']['last']);
    }

    #[Test]
    public function resource_links_point_to_the_api(): void
    {
        $body = $this->listGroups('/api/groups', ['page' => ['limit' => '1']]);

        $this->assertSame('http://localhost/api/groups/1', $body['data'][0]['links']['self']);
    }

    #[Test]
    public function links_keep_the_path_of_a_forum_installed_in_a_subdirectory(): void
    {
        $this->config('url', 'http://localhost/forum');

        $body = $this->listGroups('/forum/api/groups', ['page' => ['limit' => '1']]);

        $this->assertSame('http://localhost/forum/api/groups?page%5Blimit%5D=1&page%5Boffset%5D=1', $body['links']['next']);
        $this->assertSame('http://localhost/forum/api/groups/1', $body['data'][0]['links']['self']);
    }

    private function listGroups(string $path, array $query): array
    {
        $response = $this->send(
            $this->request('GET', $path)->withQueryParams($query)
        );

        $body = $response->getBody()->getContents();
        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }
}
