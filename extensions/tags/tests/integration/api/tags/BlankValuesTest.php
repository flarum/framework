<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\tags;

use Flarum\Tags\Tag;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class BlankValuesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'color' => '#123456', 'position' => 0, 'is_primary' => true],
            ],
        ]);
    }

    protected function save(string $method, string $path, array $attributes): ResponseInterface
    {
        return $this->send(
            $this->request($method, $path, [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => $attributes]],
            ])
        );
    }

    public static function blankRequiredValues(): array
    {
        return [
            'empty name' => ['name', ''],
            'whitespace name' => ['name', '   '],
            'empty slug' => ['slug', ''],
            'whitespace slug' => ['slug', '   '],
        ];
    }

    #[Test]
    #[DataProvider('blankRequiredValues')]
    public function a_tag_cant_be_updated_to_a_blank_name_or_slug(string $attribute, string $value): void
    {
        $response = $this->save('PATCH', '/api/tags/1', [$attribute => $value]);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());

        $tag = Tag::find(1);

        $this->assertEquals('General', $tag->name);
        $this->assertEquals('general', $tag->slug);
    }

    public static function blankColors(): array
    {
        return [
            'empty string' => [''],
            'whitespace' => ['   '],
            'null' => [null],
        ];
    }

    #[Test]
    #[DataProvider('blankColors')]
    public function a_blank_color_removes_the_color(?string $color): void
    {
        $response = $this->save('PATCH', '/api/tags/1', ['color' => $color]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Tag::find(1)->color);
    }

    #[Test]
    #[DataProvider('blankColors')]
    public function a_tag_created_with_a_blank_color_has_none(?string $color): void
    {
        $response = $this->save('POST', '/api/tags', ['name' => 'Support', 'slug' => 'support', 'color' => $color]);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Tag::firstWhere('slug', 'support')->color);
    }

    public static function invalidColors(): array
    {
        return [
            'not a hex color' => ['blue'],
            'not a string' => [['#123456']],
        ];
    }

    #[Test]
    #[DataProvider('invalidColors')]
    public function an_invalid_color_is_still_rejected(mixed $color): void
    {
        $response = $this->save('PATCH', '/api/tags/1', ['color' => $color]);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('#123456', Tag::find(1)->color);
    }
}
