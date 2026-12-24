<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SwapFinisher's promises, with the process killed before every file operation
 * of a swap, a put-back and an undo. See tests/fixtures/kill-everywhere.php,
 * which can also be run by hand for longer sweeps.
 */
final class KillEverywhereTest extends TestCase
{
    /** @var array<string, array{0: resource, 1: resource}> */
    private static array $running = [];

    /** @return array<string, list<string>> */
    public static function scenarios(): array
    {
        return [
            'an update of extensions' => ['swap'],
            'an update that fails and is put back' => ['swap-fails'],
            'an update of core' => ['swap-core'],
            'an update of core whose migrations fail' => ['swap-core-fails'],
            'undoing an update of extensions' => ['undo'],
            'undoing an update of core' => ['undo-core'],
            'put back across filesystems' => ['swap-fails', 'cross-device'],
            'undone across filesystems' => ['undo-core', 'cross-device'],
        ];
    }

    /** All at once: one after another they take minutes. */
    public static function setUpBeforeClass(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            return;
        }

        foreach (self::scenarios() as $name => $arguments) {
            $dir = sys_get_temp_dir().'/em-kill-'.bin2hex(random_bytes(4));
            mkdir($dir);
            $process = proc_open([PHP_BINARY, __DIR__.'/../fixtures/kill-everywhere.php', $dir, ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            self::$running[$name] = [$process, $pipes[1]];
        }
    }

    #[DataProvider('scenarios')]
    public function test_killed_anywhere_the_forum_ends_whole(string ...$arguments): void
    {
        if (self::$running === []) {
            $this->markTestSkipped('needs pcntl and posix');
        }

        [$process, $out] = self::$running[(string) $this->dataName()];
        $answer = (string) stream_get_contents($out);
        proc_close($process);
        $result = json_decode($answer, true);

        $this->assertIsArray($result, "the sweep itself failed: $answer");
        $this->assertGreaterThan(30, $result['points'], 'hardly anything was killed');
        $this->assertSame([], array_slice($result['broken'], 0, 10));
    }
}
