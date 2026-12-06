<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Frontend;

use Flarum\Foundation\Config;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Frontend\Document;
use Flarum\Frontend\Driver\TitleDriverInterface;
use Flarum\Testing\unit\TestCase;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\View\Factory;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class DocumentTest extends TestCase
{
    #[Test]
    #[DataProvider('pageParamUrls')]
    public function set_page_param_builds_the_right_url(string $url, ?int $page, string $expected)
    {
        $this->assertSame($expected, Document::setPageParam($url, $page));
    }

    public static function pageParamUrls(): array
    {
        return [
            'existing query keeps port and user info' => [
                'http://user:pass@localhost:8080/d/1-example?sort=newest&page=2#post',
                3,
                'http://user:pass@localhost:8080/d/1-example?sort=newest&page=3#post',
            ],
            'page 1 drops the question mark when no query is left' => [
                'http://localhost:8080/d/1-example?page=2',
                1,
                'http://localhost:8080/d/1-example',
            ],
            'page 1 keeps the other params' => [
                'http://localhost:8080/d/1-example?sort=newest&page=2',
                1,
                'http://localhost:8080/d/1-example?sort=newest',
            ],
            'page 1 with a query keeps the fragment' => [
                'http://localhost:8080/?sort=top&page=2#discussions',
                1,
                'http://localhost:8080/?sort=top#discussions',
            ],
            'no query keeps the port' => [
                'http://localhost:8080/d/1-example',
                2,
                'http://localhost:8080/d/1-example?page=2',
            ],
            'no query puts the page before the fragment' => [
                'http://localhost:8080#discussions',
                3,
                'http://localhost:8080?page=3#discussions',
            ],
            'no query and page 1 leaves the url alone' => [
                'http://localhost:8080/#discussions',
                1,
                'http://localhost:8080/#discussions',
            ],
        ];
    }

    private function documentWithRevisions(array $revisions): Document
    {
        $versioner = m::mock(VersionerInterface::class);
        $versioner->shouldReceive('getRevision')->andReturnUsing(fn (string $file) => $revisions[$file] ?? null);

        $assets = m::mock(Cloud::class);
        $assets->shouldReceive('url')->with('js')->andReturn('https://example.com/assets/js');

        $filesystem = m::mock(FilesystemFactory::class);
        $filesystem->shouldReceive('disk')->with('flarum-assets')->andReturn($assets);

        return new Document(
            m::mock(Factory::class),
            [],
            m::mock(ServerRequestInterface::class),
            m::mock(TitleDriverInterface::class),
            new Config(['url' => 'https://example.com']),
            $versioner,
            $filesystem
        );
    }

    #[Test]
    public function a_chunk_is_preloaded_from_its_revisioned_file()
    {
        $document = $this->documentWithRevisions(['js/core/forum/components/PostStream.js' => 'abc123']);

        $document->preloadChunk('core', 'forum/components/PostStream');

        $this->assertSame(
            [['href' => 'https://example.com/assets/js/core/forum/components/PostStream.abc123.js', 'as' => 'script']],
            $document->preloads
        );
    }

    #[Test]
    public function a_chunk_without_a_revision_is_not_preloaded()
    {
        $document = $this->documentWithRevisions([]);

        $document->preloadChunk('core', 'forum/components/PostStream');

        $this->assertSame([], $document->preloads);
    }
}
