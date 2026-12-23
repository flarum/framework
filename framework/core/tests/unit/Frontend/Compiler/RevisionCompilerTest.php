<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Frontend\Compiler;

use Flarum\Frontend\Compiler\FileVersioner;
use Flarum\Frontend\Compiler\JsCompiler;
use Flarum\Frontend\Compiler\JsDirectoryCompiler;
use Flarum\Frontend\Compiler\RevisionCompiler;
use Flarum\Frontend\Compiler\Source\DirectorySource;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Filesystem;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The revision is a hash of the compiled OUTPUT, so it changes if and only if
 * the bytes a client would download change. Deriving it from source mtimes got
 * both directions wrong: a redeploy or extension toggle re-touches files and
 * spuriously changed the revision for byte-identical output (firing a needless
 * "new version available" prompt for every visitor), while a genuine change
 * written within the same second kept the same mtime and was missed entirely.
 */
class RevisionCompilerTest extends TestCase
{
    private string $tmpDir;

    /** @var array<string, string> in-memory stand-in for the assets dir */
    private array $written = [];

    /** @var string[] every put() call, in order — for asserting write-churn */
    private array $putLog = [];

    /** @var string[] every get() call, in order — for asserting read-churn */
    private array $getLog = [];

    /** @var array<string, string|null> shared manifest, persists across compilers like production */
    private array $manifest = [];

    /** @var int number of manifest (rev-manifest.json) writes */
    private int $manifestWrites = 0;

    private function putsFor(string $file): int
    {
        return count(array_keys($this->putLog, $file, true));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir().'/flarum-revcompiler-'.uniqid();
        @mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmpDir.'/*') ?: []);
        @rmdir($this->tmpDir);

        parent::tearDown();
    }

    private function sourceFile(string $name, string $content): string
    {
        $path = $this->tmpDir.'/'.$name;
        file_put_contents($path, $content);

        return $path;
    }

    private function assetsDir(): Cloud
    {
        $assetsDir = m::mock(Cloud::class);
        $assetsDir->shouldReceive('put')->andReturnUsing(function ($file, $content): bool {
            $this->written[$file] = $content;
            $this->putLog[] = $file;

            return true;
        });
        $assetsDir->shouldReceive('exists')->andReturnUsing(fn ($file): bool => isset($this->written[$file]));
        $assetsDir->shouldReceive('get')->andReturnUsing(function ($file) {
            $this->getLog[] = $file;

            return $this->written[$file] ?? null;
        });
        $assetsDir->shouldReceive('url')->andReturnUsing(fn ($file): string => '/assets/'.$file);

        return $assetsDir;
    }

    private function versioner(): FileVersioner
    {
        $manifestFs = m::mock(Filesystem::class);
        $manifestFs->shouldReceive('exists')->with(FileVersioner::REV_MANIFEST)->andReturnUsing(fn (): bool => $this->manifest !== []);
        $manifestFs->shouldReceive('get')->with(FileVersioner::REV_MANIFEST)->andReturnUsing(fn (): string|false => json_encode($this->manifest));
        $manifestFs->shouldReceive('put')->with(FileVersioner::REV_MANIFEST, m::type('string'))
            ->andReturnUsing(function ($_, $json): bool {
                $this->manifest = json_decode($json, true);
                $this->manifestWrites++;

                return true;
            });

        return new FileVersioner($manifestFs);
    }

    /**
     * A fresh compiler over the shared in-memory assets dir and manifest, so
     * revisions round-trip across separate instances exactly as across requests.
     */
    private function makeCompiler(): RevisionCompiler
    {
        return new RevisionCompiler($this->assetsDir(), 'target.js', m::mock(SettingsRepositoryInterface::class), $this->versioner());
    }

    private function makeJsCompiler(): JsCompiler
    {
        return new JsCompiler($this->assetsDir(), 'chunk.js', m::mock(SettingsRepositoryInterface::class), $this->versioner());
    }

    #[Test]
    #[TestWith(['js/{ext}/forum'])]
    #[TestWith(['js\\{ext}\\forum'])]
    public function rebuilding_a_lazy_chunk_preserves_the_bytes_at_its_previous_url(string $destination)
    {
        $path = $this->sourceFile('chunk.js', 'console.log("old build");');
        $mapPath = $this->sourceFile('chunk.js.map', json_encode([
            'version' => 3, 'sources' => ['old.ts'], 'sourcesContent' => ['old build'],
            'names' => [], 'mappings' => 'AAAA',
        ]));
        $previousContainer = Container::getInstance();
        $container = new Container();
        $container->instance(SettingsRepositoryInterface::class, m::mock(SettingsRepositoryInterface::class));
        $container->instance(VersionerInterface::class, $this->versioner());
        Container::setInstance($container);

        try {
            $compiler = new class($this->assetsDir(), $destination, $this->versioner()) extends JsDirectoryCompiler {
                public function chunkUrl(DirectorySource $source): string
                {
                    return $this->compilerFor($source, $source->getFilesystem(), 'chunk.js')->getUrl();
                }
            };
            $compiler->addSources(fn ($sources) => $sources->addDirectory($this->tmpDir));
            $source = new DirectorySource($this->tmpDir);
            $this->manifest['js/core/forum/chunk.js'] = '12345678';
            $this->manifest['js\\core\\forum/chunk.js'] = '87654321';
            $this->written['js/core/forum/chunk.js'] = 'console.log("legacy build");';
            $compiler->getUrl();
            $this->assertArrayNotHasKey('js\\core\\forum/chunk.js', $this->manifest);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $this->manifest['js/core/forum/chunk.js']);
            $oldUrl = $compiler->chunkUrl($source);
            $oldFile = substr(parse_url($oldUrl, PHP_URL_PATH), strlen('/assets/'));
            $this->assertStringStartsWith('/assets/js/core/forum/chunk.', $oldUrl);
            $this->assertArrayHasKey($oldFile, $this->written, 'A legacy manifest must be republished before emitting revisioned URLs.');
            $oldContent = $this->written[$oldFile];
            $this->assertArrayHasKey('js/core/forum/chunk.js', $this->manifest);
            preg_match('~sourceMappingURL=/assets/(.+)$~', $oldContent, $mapUrl);
            $oldMap = $this->written[$mapUrl[1]];

            file_put_contents($path, 'console.log("new build");');
            file_put_contents($mapPath, json_encode([
                'version' => 3, 'sources' => ['new.ts'], 'sourcesContent' => ['new build'],
                'names' => [], 'mappings' => 'AAAA',
            ]));
            clearstatcache(true, $path);
            $compiler->commit();
            $newUrl = $compiler->chunkUrl($source);
            $newFile = substr(parse_url($newUrl, PHP_URL_PATH), strlen('/assets/'));
            preg_match('~sourceMappingURL=/assets/(.+)$~', $this->written[$newFile], $newMapUrl);
            $this->assertNotSame($mapUrl[1], $newMapUrl[1]);
            $this->assertArrayHasKey($newMapUrl[1], $this->written);
            $this->assertNotSame($oldMap, $this->written[$newMapUrl[1]]);
            $this->assertSame($oldMap, $this->written[$mapUrl[1]]);
        } finally {
            Container::setInstance($previousContainer);
        }

        $this->assertNotSame($oldUrl, $newUrl);
        $this->assertSame($oldContent, $this->written[$oldFile], 'An open tab must still receive its original chunk from its original URL.');
    }

    #[Test]
    public function force_recompiles_and_writes_even_when_output_is_identical()
    {
        // force means FORCE: recompute and write unconditionally — the
        // trust-nothing repair path for when the on-disk state can't be relied
        // on. It is not a per-request tool; routine rebuilds use plain commit().
        $path = $this->sourceFile('a.js', 'console.log(1);');

        $compiler = $this->makeCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();

        $this->assertSame(1, $this->putsFor('target.js'));

        $compiler->commit(true);

        $this->assertSame(2, $this->putsFor('target.js'), 'force must rewrite even byte-identical output');
    }

    #[Test]
    public function recommitting_identical_output_writes_nothing()
    {
        $path = $this->sourceFile('a.js', 'console.log(1);');

        $compiler = $this->makeCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();

        $puts = count($this->putLog);
        $manifestWrites = $this->manifestWrites;

        $compiler->commit();

        $this->assertSame($puts, count($this->putLog), 'unchanged output must not be rewritten');
        $this->assertSame($manifestWrites, $this->manifestWrites, 'unchanged output must not rewrite the manifest');
    }

    #[Test]
    public function empty_sources_do_not_rewrite_the_manifest_on_every_commit()
    {
        // An empty bundle (e.g. a locale CSS with no rules) has no file on disk,
        // so a naive "write when the file is missing" check re-records its
        // EMPTY_REVISION — rewriting the whole manifest — on every commit.
        $compiler = $this->makeCompiler();
        $compiler->commit();

        $manifestWrites = $this->manifestWrites;

        $compiler->commit();

        $this->assertSame($manifestWrites, $this->manifestWrites, 'an unchanged empty bundle must not rewrite the manifest');
    }

    #[Test]
    public function js_compiler_does_not_rewrite_the_sourcemap_when_output_is_unchanged()
    {
        $path = $this->sourceFile('chunk.js', 'export const x = 1;');

        $compiler = $this->makeJsCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();

        $this->assertSame(1, $this->putsFor('chunk.js.map'));

        $compiler->commit();

        $this->assertSame(1, $this->putsFor('chunk.js.map'), 'the sidecar must only be written when the bundle is');

        // A real change writes both again…
        file_put_contents($path, 'export const x = 2;');
        clearstatcache(true, $path);
        $compiler->commit();

        $this->assertSame(2, $this->putsFor('chunk.js.map'));
        $this->assertSame(2, $this->putsFor('chunk.js'));

        // …and force writes both regardless.
        $compiler->commit(true);

        $this->assertSame(3, $this->putsFor('chunk.js.map'));
        $this->assertSame(3, $this->putsFor('chunk.js'));
    }

    #[Test]
    public function recompiling_identical_output_does_not_change_the_revision()
    {
        $path = $this->sourceFile('a.js', 'console.log(1);');

        $compiler = $this->makeCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();

        $first = $compiler->getUrl();

        // Simulate a redeploy / extension toggle: the source file's mtime moves
        // on, but its CONTENT is byte-for-byte identical.
        touch($path, time() + 3600);
        clearstatcache(true, $path);

        $compiler2 = $this->makeCompiler();
        $compiler2->addSources(fn ($sources) => $sources->addFile($path));
        $compiler2->commit();

        $this->assertSame(
            $first,
            $compiler2->getUrl(),
            'A rebuild that produces identical output must keep the same revision (no spurious reload prompt).'
        );
    }

    #[Test]
    public function changing_output_changes_the_revision_even_within_the_same_second()
    {
        $path = $this->sourceFile('a.js', 'console.log(1);');

        $compiler = $this->makeCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();
        $first = $compiler->getUrl();

        // Genuinely different output — with the mtime pinned, so an mtime-based
        // revision would miss it.
        $mtime = filemtime($path);
        file_put_contents($path, 'console.log(2);');
        touch($path, $mtime);
        clearstatcache(true, $path);

        $compiler2 = $this->makeCompiler();
        $compiler2->addSources(fn ($sources) => $sources->addFile($path));
        $compiler2->commit();

        $this->assertNotSame($first, $compiler2->getUrl(), 'A rebuild that changes output must produce a new revision.');
    }

    /**
     * Extension JS is compiled per-file by JsCompiler (JsDirectoryCompiler
     * expands a DirectorySource into one JsChunkCompiler per file), which inherits
     * the same content-based revision — and its hash covers the written bundle
     * including the sourcemap comment, since that is what clients download.
     */
    #[Test]
    public function js_compiler_revision_is_content_based_and_writes_the_sourcemap()
    {
        $path = $this->sourceFile('chunk.js', 'export const x = 1;');

        $compiler = $this->makeJsCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();
        $first = $compiler->getUrl();

        $this->assertArrayHasKey('chunk.js', $this->written);
        $this->assertArrayHasKey('chunk.js.map', $this->written, 'the sourcemap sidecar must still be written');
        $this->assertStringContainsString('sourceMappingURL', $this->written['chunk.js']);

        // Identical content, moved mtime — same revision.
        touch($path, time() + 3600);
        clearstatcache(true, $path);

        $compiler2 = $this->makeJsCompiler();
        $compiler2->addSources(fn ($sources) => $sources->addFile($path));
        $compiler2->commit();

        $this->assertSame($first, $compiler2->getUrl(), 'Identical extension JS must keep its revision.');

        // Different content — new revision.
        file_put_contents($path, 'export const x = 2;');
        clearstatcache(true, $path);

        $compiler3 = $this->makeJsCompiler();
        $compiler3->addSources(fn ($sources) => $sources->addFile($path));
        $compiler3->commit();

        $this->assertNotSame($first, $compiler3->getUrl(), 'Changed extension JS must produce a new revision.');
    }

    /**
     * The revision manifest and the asset live in different stores, and nothing
     * makes the two writes atomic, so a partial rebuild can record a revision
     * for bytes that were never written. The revision then describes the file
     * incorrectly, and — because commit() renders the same correct output,
     * hashes it to the revision already on record, and skips — the stale file
     * is served for good. In production that showed up as custom LESS changes
     * appearing to save (the revision moved, the "assets changed" prompt fired)
     * while the stylesheet kept its old contents until an unrelated extension
     * toggle happened to move the hash.
     */
    #[Test]
    public function commit_repairs_a_file_that_no_longer_matches_its_revision()
    {
        $path = $this->sourceFile('a.js', 'console.log(1);');

        $compiler = $this->makeCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();

        $expected = $this->written['target.js'];
        $this->assertSame(1, $this->putsFor('target.js'));

        // The file drifts from the revision still recorded for it.
        $this->written['target.js'] = '/* not what the revision says */';

        // Sources unchanged, so the freshly rendered output still hashes to the
        // recorded revision: the equality check alone would skip and leave the
        // wrong bytes in place. Verification is what catches it.
        $second = $this->makeCompiler();
        $second->addSources(fn ($sources) => $sources->addFile($path));
        $second->commit();

        $this->assertSame(
            $expected,
            $this->written['target.js'],
            'a committed file that no longer matches its recorded revision must be rewritten'
        );
    }

    /**
     * The repair above must not cost a write on the ordinary path, where the
     * file does still match: that would rewrite every bundle on every request
     * in debug mode, which is exactly what the revision check exists to avoid.
     */
    #[Test]
    public function commit_still_writes_nothing_when_the_file_matches_its_revision()
    {
        $path = $this->sourceFile('a.js', 'console.log(1);');

        $compiler = $this->makeCompiler();
        $compiler->addSources(fn ($sources) => $sources->addFile($path));
        $compiler->commit();

        $puts = count($this->putLog);
        $manifestWrites = $this->manifestWrites;

        $second = $this->makeCompiler();
        $second->addSources(fn ($sources) => $sources->addFile($path));
        $second->commit();

        $this->assertSame($puts, count($this->putLog), 'an unchanged, intact asset must not be rewritten');
        $this->assertSame($manifestWrites, $this->manifestWrites, 'nor its revision re-recorded');
    }
}
