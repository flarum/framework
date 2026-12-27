<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Fetcher;
use PHPUnit\Framework\TestCase;

/**
 * When the web server will have re-read the update's files.
 *
 * Timed from the autoloader alone, an update that changes no classes
 * (2.0.0-rc.8 → 2.0.0) found an old timestamp, skipped the wait, and was
 * judged while php-fpm still ran the old code (wowcraft, 2026-10-09).
 */
final class CodeLiveAtTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-live-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/project/vendor/composer', 0777, true);
        mkdir($this->dir.'/work', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function liveAt(int $freq): int
    {
        $journal = new Journal(EnglishTranslator::make(), $this->dir.'/work/journal.jsonl');
        $steps = new ComposerSteps(
            EnglishTranslator::make(),
            $this->dir.'/project',
            $this->dir.'/work',
            new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'),
            new Fetcher(EnglishTranslator::make(), new \GuzzleHttp\Client(), $this->dir.'/work/staging'),
            new Applier(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/work/staging', $this->dir.'/work/trash', $journal),
            $journal,
            new \GuzzleHttp\Client(),
            vendorPath: $this->dir.'/project/vendor',
        );

        return (new \ReflectionMethod($steps, 'codeLiveAt'))->invoke($steps, $freq);
    }

    public function test_an_untouched_autoloader_does_not_end_the_wait_early(): void
    {
        $composer = $this->dir.'/project/vendor/composer';
        file_put_contents($composer.'/autoload_static.php', '<?php');
        touch($composer.'/autoload_static.php', time() - 86400 * 3);   // classes unchanged: days old
        file_put_contents($composer.'/installed.json', '{}');           // rewritten by this run

        $this->assertGreaterThanOrEqual(time() + 60, $this->liveAt(60));
    }

    public function test_it_still_counts_from_the_autoloader_when_that_is_newer(): void
    {
        $composer = $this->dir.'/project/vendor/composer';
        file_put_contents($composer.'/installed.json', '{}');
        touch($composer.'/installed.json', time() - 600);
        file_put_contents($composer.'/autoload_static.php', '<?php');

        $this->assertGreaterThanOrEqual(time() + 60, $this->liveAt(60));
    }
}
