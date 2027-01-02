<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\extension;

use Flarum\Extend;
use Flarum\Extension\Bisect;
use Flarum\Extension\BisectState;
use Flarum\Formatter\Formatter;
use Flarum\Foundation\Console\CacheClearCommand;
use Flarum\Foundation\Event\ClearingCache;
use Flarum\Foundation\Paths;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Cache\Store;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * The process that runs a bisect step booted before the step changed which
 * extensions are enabled, so it must not build anything from them.
 */
class BisectTest extends TestCase
{
    private const array EXTENSIONS = ['acme-a', 'acme-b', 'acme-c', 'acme-d'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setting(BisectState::SETTING, json_encode(['ids' => self::EXTENSIONS, 'low' => 0, 'high' => 3]));
    }

    protected function allowedRepeatedQueries(): array
    {
        return [
            // A fixed number of settings: the extensions, the mode and a flag per frontend.
            'into '.$this->database()->getQueryGrammar()->wrapTable('settings'),
        ];
    }

    private function make(string $abstract): mixed
    {
        return $this->app()->getContainer()->make($abstract);
    }

    private function buildEverything(): void
    {
        foreach (['forum', 'admin', 'common'] as $frontend) {
            $this->make(VersionerInterface::class)->putRevision($frontend.'.js', 'built');
            $this->make(SettingsRepositoryInterface::class)->delete('assets_dirty.'.$frontend);
        }

        $this->make(Formatter::class)->warm();
        $this->assertNotNull($this->cachedFormatter());
    }

    private function cachedFormatter(): mixed
    {
        return $this->make('cache.filestore')->get('flarum.formatter');
    }

    private function assertLeftToTheNextProcess(): void
    {
        foreach (['forum', 'admin', 'common'] as $frontend) {
            $this->assertEquals(
                1,
                $this->make(SettingsRepositoryInterface::class)->get('assets_dirty.'.$frontend),
                "The $frontend assets should be flagged for the next request to rebuild."
            );
            $this->assertSame(
                'built',
                $this->make(VersionerInterface::class)->getRevision($frontend.'.js'),
                "The $frontend assets should not be compiled by the process that changed the extensions."
            );
        }

        $this->assertNull($this->cachedFormatter(), 'The formatter should be left for the next request to build.');
    }

    private function enabled(): array
    {
        return json_decode($this->make(SettingsRepositoryInterface::class)->get('extensions_enabled'), true);
    }

    private function post(array $body): int
    {
        return $this->send(
            $this->request('POST', '/api/extension-bisect', ['authenticatedAs' => 1, 'json' => $body])
        )->getStatusCode();
    }

    #[Test]
    public function every_step_in_one_process_leaves_the_rebuild_to_the_next_process()
    {
        $this->buildEverything();

        $steps = [];

        $result = $this->make(Bisect::class)->checkIssueUsing(function () use (&$steps): bool {
            $this->assertLeftToTheNextProcess();

            $steps[] = $this->enabled();

            // What a visitor does before the question is answered.
            $this->buildEverything();

            return in_array('acme-c', $this->enabled());
        })->run();

        $this->assertSame([['acme-a', 'acme-b'], ['acme-a', 'acme-b', 'acme-c']], $steps);
        $this->assertSame('acme-c', $result['extension']);
        $this->assertSame(self::EXTENSIONS, $this->enabled());
        $this->assertLeftToTheNextProcess();
    }

    #[Test]
    public function a_step_from_the_admin_panel_leaves_the_rebuild_to_the_next_request()
    {
        $this->buildEverything();

        $this->assertSame(200, $this->post(['issue' => true]));

        $this->assertSame(['acme-a'], $this->enabled());
        $this->assertLeftToTheNextProcess();
    }

    #[Test]
    public function stopping_from_the_admin_panel_leaves_the_rebuild_to_the_next_request()
    {
        $this->buildEverything();

        $this->assertSame(204, $this->post(['end' => true]));

        $this->assertSame(self::EXTENSIONS, $this->enabled());
        $this->assertLeftToTheNextProcess();
    }

    /**
     * A step can enable an extension without the one whose Less it uses.
     */
    #[Test]
    public function a_step_whose_assets_do_not_compile_can_still_be_stopped_from_the_admin_panel()
    {
        $less = $this->tmpDir().'/storage/needs-another-extension.less';
        file_put_contents($less, '.acme { color: @defined-by-another-extension; }');

        $this->extend((new Extend\Frontend('forum'))->css($less));

        try {
            $this->make(SettingsRepositoryInterface::class)->set('assets_dirty.forum', 1);

            $this->assertSame(204, $this->post(['end' => true]));
        } finally {
            unlink($less);
        }

        $this->assertSame(self::EXTENSIONS, $this->enabled());
    }

    #[Test]
    public function a_cache_store_that_cannot_be_emptied_leaves_nothing_stale()
    {
        $this->buildEverything();

        $store = m::mock(Store::class);
        $store->shouldReceive('flush')->andReturn(false);
        $this->app()->getContainer()->when(CacheClearCommand::class)->needs(Store::class)->give(fn () => $store);

        $this->make(Bisect::class)->end();

        $this->assertLeftToTheNextProcess();
    }

    #[Test]
    public function an_extension_that_fails_while_the_cache_is_cleared_leaves_nothing_stale()
    {
        $this->extend(
            (new Extend\Event)->listen(ClearingCache::class, function (): never {
                throw new RuntimeException('broken extension');
            })
        );

        $this->buildEverything();

        try {
            $this->make(Bisect::class)->end();
            $this->fail('The listener should have been called.');
        } catch (RuntimeException $e) {
            $this->assertSame('broken extension', $e->getMessage());
        }

        $this->assertSame(self::EXTENSIONS, $this->enabled());
        $this->assertLeftToTheNextProcess();
    }

    #[Test]
    public function it_still_empties_the_caches()
    {
        $cleared = 0;

        $this->extend(
            (new Extend\Event)->listen(ClearingCache::class, function () use (&$cleared): void {
                $cleared++;
            })
        );

        $this->make(Store::class)->put('acme', 'cached', 60);

        $view = $this->make(Paths::class)->storage.'/views/compiled.php';
        touch($view);

        $this->make(Bisect::class)->end();

        $this->assertNull($this->make(Store::class)->get('acme'));
        $this->assertFileDoesNotExist($view);
        $this->assertSame(1, $cleared);
    }
}
