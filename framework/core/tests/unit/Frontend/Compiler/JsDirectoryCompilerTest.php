<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Frontend\Compiler;

use Flarum\Frontend\Compiler\FileVersioner;
use Flarum\Frontend\Compiler\JsDirectoryCompiler;
use Flarum\Frontend\Compiler\Source\DirectorySource;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class JsDirectoryCompilerTest extends TestCase
{
    private string $root;
    private FilesystemAdapter $assets;
    private ?Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/flarum-jsdir-'.uniqid();
        mkdir($this->root.'/source/components', 0777, true);
        mkdir($this->root.'/assets', 0777, true);

        $local = new LocalFilesystemAdapter($this->root.'/assets');
        $this->assets = new FilesystemAdapter(new Flysystem($local), $local, ['url' => '/assets']);

        $container = new Container();
        $container->instance(SettingsRepositoryInterface::class, m::mock(SettingsRepositoryInterface::class));
        $container->instance(VersionerInterface::class, new FileVersioner($this->assets));
        $this->previousContainer = Container::getInstance();
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        (new Filesystem())->deleteDirectory($this->root);

        parent::tearDown();
    }

    private function compiler(): JsDirectoryCompiler
    {
        $compiler = new JsDirectoryCompiler($this->assets, 'js/{ext}/forum', Container::getInstance()->make(VersionerInterface::class));
        $compiler->addSources(fn ($sources) => $sources->addDirectory($this->root.'/source', 'acme-thing'));

        return $compiler;
    }

    #[Test]
    public function removing_unversioned_chunks_deletes_only_the_bare_names_of_this_sources_chunks()
    {
        file_put_contents($this->root.'/source/components/Modal.js', 'console.log("current build");');

        $this->assets->put('js/acme-thing/forum/components/Modal.js', 'console.log("old build");');
        $this->assets->put('js/acme-thing/forum/components/Modal.js.map', '{}');
        // Content-addressed chunks from a previous build stay for open tabs.
        $previous = 'js/acme-thing/forum/components/Modal.'.str_repeat('a', 32).'.js';
        $this->assets->put($previous, 'console.log("previous build");');
        $this->assets->put($previous.'.map', '{}');
        $this->assets->put('js/other/forum/components/Modal.js', 'console.log("old build");');

        $compiler = $this->compiler();
        $compiler->commit();

        // A rebuild alone leaves them: deleting on every rebuild costs remote disks a request per chunk.
        $this->assertTrue($this->assets->exists('js/acme-thing/forum/components/Modal.js'));

        $compiler->removeUnversionedChunks();

        $files = $this->assets->allFiles('js');

        $this->assertNotContains('js/acme-thing/forum/components/Modal.js', $files);
        $this->assertNotContains('js/acme-thing/forum/components/Modal.js.map', $files);
        $this->assertContains($previous, $files);
        $this->assertContains($previous.'.map', $files);
        $this->assertContains('js/other/forum/components/Modal.js', $files);
        $this->assertCount(1, preg_grep('~^js/acme-thing/forum/components/Modal\.(?!a{32})[0-9a-f]{32}\.js$~', $files));
        $this->assertCount(1, preg_grep('~^js/acme-thing/forum/components/Modal\.(?!a{32})[0-9a-f]{32}\.js\.map$~', $files));
    }

    #[Test]
    public function mime_type_is_not_detected_for_chunks_and_their_source_maps()
    {
        file_put_contents($this->root.'/source/components/Modal.js', 'console.log("current build");');
        file_put_contents($this->root.'/source/components/Modal.js.map', '{"version":3,"sources":["Modal.js"],"names":[],"mappings":"AAAA"}');
        file_put_contents($this->root.'/source/components/notes.txt', 'Not a chunk.');

        $local = new LocalFilesystemAdapter($this->root.'/source');
        $filesystem = new class(new Flysystem($local), $local, ['root' => $this->root.'/source']) extends FilesystemAdapter {
            /** @var string[] */
            public array $detected = [];

            public function mimeType($path)
            {
                $this->detected[] = $path;

                return parent::mimeType($path);
            }
        };

        $source = m::mock(DirectorySource::class);
        $source->shouldReceive('getFilesystem')->andReturn($filesystem);
        $source->shouldReceive('getExtensionId')->andReturn('acme-thing');

        $compiler = new class($this->assets, 'js/{ext}/forum', Container::getInstance()->make(VersionerInterface::class), $source) extends JsDirectoryCompiler {
            public function __construct(Cloud $assetsDir, string $destinationPath, VersionerInterface $versioner, private DirectorySource $source)
            {
                parent::__construct($assetsDir, $destinationPath, $versioner);
            }

            protected function getSources(): array
            {
                return [$this->source];
            }
        };

        $compiler->getUrl();

        // Any other file still falls back to its MIME type.
        $this->assertSame(['components/notes.txt'], $filesystem->detected);

        $files = $this->assets->allFiles('js');

        $this->assertCount(1, preg_grep('~/Modal\.[0-9a-f]{32}\.js$~', $files));
        $this->assertCount(1, preg_grep('~/Modal\.[0-9a-f]{32}\.js\.map$~', $files));
        $this->assertCount(2, $files);
    }

    #[Test]
    public function chunks_that_could_not_be_deleted_are_named()
    {
        file_put_contents($this->root.'/source/components/Modal.js', 'console.log("current build");');
        $this->assets->put('js/acme-thing/forum/components/Modal.js', 'console.log("old build");');

        chmod($this->root.'/assets/js/acme-thing/forum/components', 0555);

        try {
            $this->compiler()->removeUnversionedChunks();
            $this->fail('A failed delete was not reported.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('js/acme-thing/forum/components/Modal.js', $e->getMessage());
        } finally {
            chmod($this->root.'/assets/js/acme-thing/forum/components', 0777);
        }
    }
}
