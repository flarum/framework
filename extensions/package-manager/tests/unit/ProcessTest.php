<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\Process;
use Flarum\ExtensionManager\Work\Subprocess;
use PHPUnit\Framework\TestCase;

class ProcessTest extends TestCase
{
    public function test_the_exit_status_is_independent_of_output_on_either_stream(): void
    {
        $script = 'echo $argv[1]; fwrite(STDERR, "diagnostic"); exit((int) $argv[2]);';

        foreach ([0, 7] as $code) {
            $result = Process::run(EnglishTranslator::make(), [PHP_BINARY, '-r', $script, "it's a literal \$argument", (string) $code], __DIR__);

            $this->assertSame($code, $result['code']);
            $this->assertStringContainsString("it's a literal \$argument", $result['output']);
            $this->assertStringContainsString('diagnostic', $result['output']);
        }
    }

    public function test_child_status_survives_automatic_reaping_when_phpinfo_is_disabled(): void
    {
        if (! function_exists('pcntl_signal')) {
            $this->markTestSkipped('Simulating automatic child reaping requires pcntl.');
        }

        $process = new Subprocess([PHP_BINARY, '-d', 'disable_functions=phpinfo', __DIR__.'/../fixtures/child-status.php']);
        $process->mustRun();

        $this->assertSame([-1, 0, 7], json_decode($process->getOutput(), true));
    }
}
