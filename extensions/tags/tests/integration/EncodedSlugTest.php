<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Tags\Tag;
use Flarum\Tags\Utf8SlugDriver;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A slug may hold characters that mean something else in an encoded URL: a "+",
 * or what looks like a percent escape.
 */
class EncodedSlugTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected const TAGS = [
        1 => 'plain',
        2 => 'c++',
        3 => 'a%20b',
        4 => '测试',
        5 => 'x,y',
        6 => '100%',
        7 => '"quoted"',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $tags = $discussions = $links = [];
        $date = Carbon::parse('2020-01-01')->toDateTimeString();

        foreach (self::TAGS as $id => $slug) {
            $tags[] = ['id' => $id, 'name' => "Tag $id", 'slug' => $slug, 'position' => $id];
            $discussions[] = ['id' => $id, 'title' => "Discussion $id", 'created_at' => $date, 'last_posted_at' => $date, 'user_id' => 1, 'comment_count' => 1, 'is_private' => 0];
            $links[] = ['discussion_id' => $id, 'tag_id' => $id];
        }

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Tag::class => $tags,
            Discussion::class => $discussions,
            'discussion_tag' => $links,
        ]);
    }

    public static function paths(): array
    {
        return [
            'plain' => ['plain', 1],
            'raw plus' => ['c++', 2],
            'encoded plus' => ['c%2B%2B', 2],
            'percent escape' => ['a%2520b', 3],
            'non-ASCII' => ['%E6%B5%8B%E8%AF%95', 4],
            'comma' => ['x%2Cy', 5],
            'raw comma' => ['x,y', 5],
            'lone percent' => ['100%25', 6],
            'quotes' => ['%22quoted%22', 7],
        ];
    }

    #[Test]
    #[DataProvider('paths')]
    public function the_api_finds_the_tag(string $path, int $id): void
    {
        $response = $this->send($this->request('GET', "/api/tags/$path"));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals($id, json_decode((string) $response->getBody(), true)['data']['id']);
    }

    #[Test]
    #[DataProvider('paths')]
    public function the_tag_page_shows_the_tag_and_its_discussions(string $path, int $id): void
    {
        $this->assertTagPage($path, $id, self::TAGS[$id]);
    }

    #[Test]
    #[DataProvider('paths')]
    public function the_tag_page_works_with_the_id_with_slug_driver(string $path, int $id): void
    {
        $this->setting('slug_driver_'.Tag::class, 'id_with_slug');

        $this->assertTagPage("$id-$path", $id, "$id-".self::TAGS[$id]);
    }

    protected function assertTagPage(string $path, int $id, string $slug): void
    {
        $response = $this->send($this->request('GET', "/t/$path"));

        $this->assertEquals(200, $response->getStatusCode());

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);
        $document = json_decode(html_entity_decode($matches[1]), true)['apiDocument'];

        $this->assertEquals([(string) $id], array_column($document['data'], 'id'));
        $this->assertContains($slug, array_column(array_column($document['included'], 'attributes'), 'slug'));
    }

    #[Test]
    public function the_discussion_filter_finds_the_tags(): void
    {
        foreach (['c++' => ['2'], 'a%20b' => ['3'], '测试' => ['4'], '100%' => ['6'], 'c++,测试' => ['2', '4']] as $filter => $ids) {
            $response = $this->send(
                $this->request('GET', '/api/discussions')->withQueryParams(['filter' => ['tag' => $filter]])
            );

            $this->assertEquals(200, $response->getStatusCode());
            $this->assertEqualsCanonicalizing($ids, array_column(json_decode((string) $response->getBody(), true)['data'], 'id'), $filter);
        }
    }

    /**
     * Extensions hand the driver route parameters, which are still encoded.
     */
    #[Test]
    #[DataProvider('paths')]
    public function the_driver_finds_a_tag_by_its_encoded_slug(string $path, int $id): void
    {
        $this->app();

        $driver = resolve(Utf8SlugDriver::class);
        $actor = User::findOrFail(1);

        $this->assertEquals($id, $driver->fromSlug($path, $actor)->id);

        $found = $driver->fromSlugs([$path, 'missing', 'missing%2B'], $actor);

        $this->assertEquals([$path], $found->keys()->all());
        $this->assertEquals($id, $found[$path]->id);
    }

    #[Test]
    public function the_driver_prefers_the_tag_whose_slug_it_was_given(): void
    {
        $this->prepareDatabase([
            Tag::class => [
                ['id' => 8, 'name' => 'Escaped', 'slug' => 'c%2B%2B', 'position' => 8],
            ],
        ]);
        $this->app();

        $driver = resolve(Utf8SlugDriver::class);
        $actor = User::findOrFail(1);

        $this->assertEquals(8, $driver->fromSlug('c%2B%2B', $actor)->id);
        $this->assertEquals(2, $driver->fromSlug('c++', $actor)->id);
        $this->assertEquals(
            ['c%2B%2B' => 8, 'c++' => 2],
            $driver->fromSlugs(['c%2B%2B', 'c++'], $actor)->map(fn (Tag $tag): int => $tag->id)->all()
        );
    }

    #[Test]
    public function the_driver_keys_a_tag_by_every_spelling_it_was_asked_for(): void
    {
        $this->app();

        $found = resolve(Utf8SlugDriver::class)->fromSlugs(['c%2B%2B', 'C%2b%2b', 'C%2B%2B'], User::findOrFail(1));

        $this->assertEquals(['c%2B%2B', 'C%2b%2b', 'C%2B%2B'], $found->keys()->all());
    }

    #[Test]
    public function the_driver_does_not_find_a_missing_tag_by_its_encoded_slug(): void
    {
        $this->app();

        $this->expectException(ModelNotFoundException::class);

        resolve(Utf8SlugDriver::class)->fromSlug('missing%2B', User::findOrFail(1));
    }
}
