<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\content;

use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class TagsPageTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Primary', 'slug' => 'c#', 'position' => 0, 'is_primary' => true],
                ['id' => 2, 'name' => 'Child', 'slug' => 'why?', 'position' => 0, 'parent_id' => 1, 'is_primary' => true],
                ['id' => 3, 'name' => 'Secondary', 'slug' => '100%', 'position' => null, 'is_primary' => false],
            ],
        ]);
    }

    #[Test]
    #[DataProvider('drivers')]
    public function the_links_in_the_content_lead_to_the_tags(?string $driver, array $paths)
    {
        if ($driver) {
            $this->setting('slug_driver_'.Tag::class, $driver);
        }

        $response = $this->send($this->request('GET', '/tags'));

        $this->assertEquals(200, $response->getStatusCode());

        preg_match_all('/<a href="http:\/\/localhost(\/t\/[^"]*)">/', (string) $response->getBody(), $links);

        $this->assertEquals($paths, $links[1]);

        foreach ($links[1] as $path) {
            $this->assertEquals(200, $this->send($this->request('GET', $path))->getStatusCode(), $path);
        }
    }

    public static function drivers(): array
    {
        return [
            'default driver' => [null, ['/t/c%23', '/t/why%3F', '/t/100%25']],
            'id_with_slug driver' => ['id_with_slug', ['/t/1-c%23', '/t/2-why%3F', '/t/3-100%25']],
        ];
    }
}
