<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Formatter;

use FilesystemIterator;
use Flarum\Formatter\Formatter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Renderer;

final class FormatterStaleCacheTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheDir = sys_get_temp_dir().'/flarum-formatter-'.bin2hex(random_bytes(8));
        mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->cacheDir) as $file) {
            unlink($file->getPathname());
        }

        rmdir($this->cacheDir);

        parent::tearDown();
    }

    #[Test]
    public function rendering_rebuilds_a_formatter_whose_renderer_class_file_is_gone(): void
    {
        $cache = $this->cacheWith($this->staleBundle());

        $formatter = new Formatter($cache, $this->cacheDir);

        $this->assertSame('hello', $formatter->render('<t>hello</t>'));
        $this->assertInstanceOf(Renderer::class, $cache->get('flarum.formatter')['renderer']);
    }

    #[Test]
    public function warming_rebuilds_a_formatter_whose_renderer_class_file_is_gone(): void
    {
        $cache = $this->cacheWith($this->staleBundle());

        (new Formatter($cache, $this->cacheDir))->warm();

        $this->assertInstanceOf(Renderer::class, $cache->get('flarum.formatter')['renderer']);
        $this->assertNotEmpty($cache->get('flarum.formatter')['js']);
    }

    #[Test]
    public function rendering_works_when_the_rebuilt_formatter_cannot_be_stored(): void
    {
        // Cache files the web server cannot delete or replace, e.g. written by
        // `cache:clear` run as another user.
        $store = new UnwritableArrayStore(serializesValues: true);
        $store->seed('flarum.formatter', $this->staleBundle());

        $formatter = new Formatter(new Repository($store), $this->cacheDir);

        $this->assertSame('hello', $formatter->render('<t>hello</t>'));
    }

    #[Test]
    public function a_cached_renderer_whose_class_is_not_loaded_yet_is_reused(): void
    {
        $store = new UnwritableArrayStore(serializesValues: true);
        $store->seed('flarum.formatter', $this->bundleCompiledByAnotherProcess($class));

        $formatter = new Formatter(new Repository($store), $this->cacheDir);

        $this->assertSame('<b>compiled elsewhere</b>', $formatter->render('<r><GREET/></r>'));
        $this->assertInstanceOf($class, $store->get('flarum.formatter')['renderer']);
        $this->assertSame(0, $store->writes, 'A valid cached formatter was rebuilt.');
    }

    #[Test]
    public function warming_reuses_a_cached_renderer_whose_class_is_not_loaded_yet(): void
    {
        $store = new UnwritableArrayStore(serializesValues: true);
        $store->seed('flarum.formatter', $this->bundleCompiledByAnotherProcess($class));

        (new Formatter(new Repository($store), $this->cacheDir))->warm();

        $this->assertSame(0, $store->writes, 'A valid cached formatter was rebuilt.');
    }

    #[Test]
    public function a_subclass_reading_its_own_cache_key_still_loads_its_renderer_class(): void
    {
        $cache = new Repository(new ArrayStore(serializesValues: true));
        $cache->forever('acme.formatter', $this->bundleCompiledByAnotherProcess($class));
        $formatter = new class($cache, $this->cacheDir) extends Formatter {
            protected function getComponent(string $name): mixed
            {
                return $this->cache->get('acme.formatter')[$name];
            }
        };

        $this->assertSame('<b>compiled elsewhere</b>', $formatter->render('<r><GREET/></r>'));
    }

    #[Test]
    public function parsing_and_the_javascript_keep_using_the_cached_entry(): void
    {
        $bundle = $this->bundleCompiledByAnotherProcess($class);
        $bundle['renderer'] = $this->staleBundle()['renderer'];

        $store = new UnwritableArrayStore(serializesValues: true);
        $store->seed('flarum.formatter', $bundle);

        $formatter = new Formatter(new Repository($store), $this->cacheDir);

        $this->assertSame('<r><GREET>[greet]</GREET></r>', $formatter->parse('[greet]'));
        $this->assertSame($bundle['js'], $formatter->getJs());
        $this->assertSame(0, $store->writes, 'Only the renderer needs its class file.');
    }

    #[Test]
    public function parsing_after_a_rebuild_uses_the_rebuilt_parser(): void
    {
        // The stale entry was built before [greet] existed.
        $old = (new Configurator)->finalize();
        $cache = $this->cacheWith(['renderer' => $this->staleBundle()['renderer'], 'parser' => $old['parser'], 'js' => '']);

        $formatter = new Formatter($cache, $this->cacheDir);
        $formatter->addConfigurationCallback(function (Configurator $config): void {
            $config->BBCodes->addCustom('[greet]', '<b>hi</b>');
        });

        $this->assertSame('<t>[greet]</t>', $formatter->parse('[greet]'));
        $formatter->render('<t>hello</t>');

        $this->assertSame('<r><GREET>[greet]</GREET></r>', $formatter->parse('[greet]'));
    }

    /**
     * A valid formatter whose renderer class this process has not declared,
     * as a fresh request finds it.
     */
    private function bundleCompiledByAnotherProcess(?string &$class): array
    {
        $configurator = new Configurator;
        $configurator->rendering->setEngine('PHP');
        $configurator->rendering->getEngine()->cacheDir = $this->cacheDir; // @phpstan-ignore-line
        $configurator->BBCodes->addCustom('[greet]', '<b>compiled elsewhere</b>');
        $configurator->enableJavaScript();
        $bundle = $configurator->finalize();

        $class = 'Renderer_'.bin2hex(random_bytes(20));
        $engine = $configurator->rendering->getEngine();
        $engine->className = $class; // @phpstan-ignore-line
        $bundle['renderer'] = $this->incompleteInstanceOf($class);
        file_put_contents("$this->cacheDir/$class.php", "<?php\n".$engine->generate($configurator->rendering)); // @phpstan-ignore-line

        return $bundle;
    }

    private function staleBundle(): array
    {
        return [
            'renderer' => $this->incompleteInstanceOf('Renderer_'.bin2hex(random_bytes(20))),
            'parser' => null,
            'js' => '',
        ];
    }

    private function incompleteInstanceOf(string $class): object
    {
        return unserialize('O:'.strlen($class).':"'.$class.'":0:{}');
    }

    private function cacheWith(array $bundle): Repository
    {
        $cache = new Repository(new ArrayStore(serializesValues: true));
        $cache->forever('flarum.formatter', $bundle);

        return $cache;
    }
}

class UnwritableArrayStore extends ArrayStore
{
    public int $writes = 0;

    public function seed(string $key, mixed $value): void
    {
        parent::put($key, $value, 0);
    }

    public function put($key, $value, $seconds)
    {
        $this->writes++;

        return false;
    }

    public function forever($key, $value)
    {
        return $this->put($key, $value, 0);
    }

    public function forget($key)
    {
        return false;
    }
}
