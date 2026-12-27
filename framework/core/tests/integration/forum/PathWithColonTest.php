<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A slug that ends in a colon and digits is read as a port by parse_url(), so
 * building the internal API request from it used to throw a 500.
 */
class PathWithColonTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Hello', 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'is_private' => 0],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>'],
            ],
        ]);
    }

    public static function paths(): array
    {
        return [
            // No user has this username.
            'user' => ['/u/normal:3', 404],
            // The id at the front still finds the discussion, as with any other slug.
            'discussion' => ['/d/1-hello:3', 200],
        ];
    }

    #[Test]
    #[DataProvider('paths')]
    public function a_slug_ending_in_a_colon_and_digits_is_not_a_server_error(string $path, int $status)
    {
        // A web server builds this URI from its parts, so set the path the same
        // way: passing it to request() would parse it as a whole URL.
        $request = $this->request('GET', '/')->withUri((new Uri())->withPath($path));

        $response = $this->send($request);

        $this->assertEquals($status, $response->getStatusCode());
    }

    #[Test]
    public function the_plain_user_page_still_works()
    {
        $response = $this->send($this->request('GET', '/u/normal'));

        $this->assertEquals(200, $response->getStatusCode());
    }
}
