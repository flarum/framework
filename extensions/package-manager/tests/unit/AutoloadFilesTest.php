<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Work\AutoloadFiles;
use PHPUnit\Framework\TestCase;

/**
 * Composer requires every `autoload.files` entry on every request, without
 * checking it exists. Removing irmmr/flarum-ext-rtl moved its files entry away
 * mid-run, and every request after that, the updater's own included, died in
 * the autoloader (ClaudiusH, 2026-10-19).
 */
final class AutoloadFilesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-autoload-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/vendor/composer', 0775, true);
        mkdir($this->dir.'/vendor/acme/kept', 0775, true);
        mkdir($this->dir.'/src', 0775, true);
        file_put_contents($this->dir.'/vendor/acme/kept/helpers.php', '<?php');
        file_put_contents($this->dir.'/src/root.php', '<?php');

        file_put_contents($this->dir.'/vendor/composer/autoload_static.php', <<<'PHP'
<?php

namespace Composer\Autoload;

class ComposerStaticInitTest
{
    public static $files = array (
        '0123456789abcdef0123456789abcdef' => __DIR__ . '/..' . '/acme/kept/helpers.php',
        'fedcba9876543210fedcba9876543210' => __DIR__ . '/..' . '/irmmr/flarum-ext-rtl/src/Overrides/Frontend/Compiler/LessCompiler.php',
        'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' => __DIR__ . '/../..' . '/src/root.php',
        'dddddddddddddddddddddddddddddddd' => __DIR__ . '/../..' . '/src/gone.php',
    );

    public static $classMap = array (
        'Irmmr\\Gone' => __DIR__ . '/..' . '/irmmr/flarum-ext-rtl/src/Gone.php',
    );
}

PHP);

        file_put_contents($this->dir.'/vendor/composer/autoload_files.php', <<<'PHP'
<?php

$vendorDir = dirname(__DIR__);
$baseDir = dirname($vendorDir);

return array(
    '0123456789abcdef0123456789abcdef' => $vendorDir . '/acme/kept/helpers.php',
    'fedcba9876543210fedcba9876543210' => $vendorDir . '/irmmr/flarum-ext-rtl/src/Overrides/Frontend/Compiler/LessCompiler.php',
    'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => $baseDir . '/src/root.php',
    'cccccccccccccccccccccccccccccccc' => $baseDir . '/src/gone.php',
);

PHP);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_entries_whose_file_left_are_dropped_and_the_rest_kept(): void
    {
        $pruned = AutoloadFiles::pruneMissing($this->dir.'/vendor');

        $this->assertSame([
            $this->dir.'/vendor/irmmr/flarum-ext-rtl/src/Overrides/Frontend/Compiler/LessCompiler.php',
            $this->dir.'/src/gone.php',
        ], $pruned);

        $static = file_get_contents($this->dir.'/vendor/composer/autoload_static.php');
        $files = file_get_contents($this->dir.'/vendor/composer/autoload_files.php');

        $this->assertStringNotContainsString('Overrides', $static);
        $this->assertStringContainsString('/acme/kept/helpers.php', $static);
        $this->assertStringContainsString("'/src/root.php'", $static);
        $this->assertStringNotContainsString('gone.php', $static);
        // Only `files` entries: a class map line is never required up front.
        $this->assertStringContainsString("'Irmmr\\\\Gone'", $static);
        $this->assertStringNotContainsString('Overrides', $files);
        $this->assertStringNotContainsString('gone.php', $files);
        $this->assertStringContainsString("\$baseDir . '/src/root.php'", $files);
    }

    /** A withdraw that could not be written must stop the swap before anything moves. */
    public function test_a_withdraw_that_cannot_be_written_fails_loudly(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can write anything');
        }

        chmod($this->dir.'/vendor/composer', 0555);
        $thrown = false;

        // Not $this->fail() inside the try: PHPUnit's failure is a RuntimeException too.
        try {
            AutoloadFiles::withdraw($this->dir.'/vendor', ['acme/kept'], '');
        } catch (\RuntimeException) {
            $thrown = true;
        } finally {
            chmod($this->dir.'/vendor/composer', 0775);
        }

        $this->assertTrue($thrown, 'a withdraw that was not written must not pass silently');
    }

    public function test_a_swap_withdraws_its_packages_entries_but_never_the_bootstrap(): void
    {
        mkdir($this->dir.'/vendor/flarum/extension-manager/bootstrap', 0775, true);
        $hook = $this->dir.'/vendor/flarum/extension-manager/bootstrap/web-reset.php';
        file_put_contents($hook, '<?php');
        $files = $this->dir.'/vendor/composer/autoload_files.php';
        file_put_contents($files, str_replace("return array(\n", "return array(\n    'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' => \$vendorDir . '/flarum/extension-manager/bootstrap/web-reset.php',\n", (string) file_get_contents($files)));

        $dropped = AutoloadFiles::withdraw($this->dir.'/vendor', ['acme/kept', 'flarum/extension-manager'], $hook);

        $this->assertSame([$this->dir.'/vendor/acme/kept/helpers.php'], $dropped);
        $this->assertFileExists($this->dir.'/vendor/acme/kept/helpers.php', 'only the entry goes, never the file');
        $left = (string) file_get_contents($files);
        $this->assertStringNotContainsString('/acme/kept/helpers.php', $left);
        $this->assertStringContainsString('/flarum/extension-manager/bootstrap/web-reset.php', $left);
        $this->assertStringContainsString("\$baseDir . '/src/root.php'", $left);
    }

    public function test_the_pruned_autoloader_still_loads(): void
    {
        AutoloadFiles::pruneMissing($this->dir.'/vendor');

        $files = require $this->dir.'/vendor/composer/autoload_files.php';

        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $this->assertFileExists($file);
        }
    }

    public function test_nothing_is_written_when_every_file_is_there(): void
    {
        unlink($this->dir.'/vendor/composer/autoload_files.php');
        $static = $this->dir.'/vendor/composer/autoload_static.php';
        file_put_contents($static, str_replace(
            [
                "        'fedcba9876543210fedcba9876543210' => __DIR__ . '/..' . '/irmmr/flarum-ext-rtl/src/Overrides/Frontend/Compiler/LessCompiler.php',\n",
                "        'dddddddddddddddddddddddddddddddd' => __DIR__ . '/../..' . '/src/gone.php',\n",
            ],
            '',
            file_get_contents($static)
        ));
        touch($static, 1000);

        $this->assertSame([], AutoloadFiles::pruneMissing($this->dir.'/vendor'));
        clearstatcache();
        $this->assertSame(1000, filemtime($static));
    }

    /** What Composer itself calls while it rebuilds: the entry goes back, after the early bootstrap's, in both maps. */
    public function test_the_entries_of_packages_in_place_again_go_back_last(): void
    {
        $vendor = sys_get_temp_dir().'/mw-admit-'.bin2hex(random_bytes(4));
        mkdir($vendor.'/composer', 0775, true);
        mkdir($vendor.'/react/promise/src', 0775, true);
        touch($vendor.'/react/promise/src/functions.php');
        touch($vendor.'/own.php');
        file_put_contents($vendor.'/react/promise/composer.json', json_encode(['autoload' => ['files' => ['src/functions.php', 'src/missing.php', "src/it's.php"]]]));
        file_put_contents($vendor.'/composer/autoload_files.php', "<?php\n\n\$vendorDir = dirname(__DIR__);\n\nreturn array(\n    '00000000000000000000000000000000' => \$vendorDir . '/own.php',\n);\n");
        file_put_contents($vendor.'/composer/autoload_static.php', "<?php\n\nclass AdmitStaticProbe\n{\n    public static \$files = array (\n        '00000000000000000000000000000000' => __DIR__ . '/..' . '/own.php',\n    );\n\n    public static \$other = array (\n    );\n}\n");

        AutoloadFiles::admit($vendor, ['react/promise' => 'react/promise']);
        AutoloadFiles::admit($vendor, ['react/promise' => 'react/promise']);   // twice is once

        $want = [str_repeat('0', 32) => '/own.php', md5('react/promise:src/functions.php') => '/react/promise/src/functions.php'];
        $this->assertSame(array_map(fn (string $path): string => $vendor.$path, $want), require $vendor.'/composer/autoload_files.php');
        require $vendor.'/composer/autoload_static.php';
        $this->assertSame(array_map(fn (string $path): string => $vendor.'/composer/..'.$path, $want), \AdmitStaticProbe::$files);
        $this->assertSame([], \AdmitStaticProbe::$other);
        exec('rm -rf '.escapeshellarg($vendor));
    }
}
