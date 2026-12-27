<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\PinnedRequirements;
use Flarum\ExtensionManager\Work\PlanFile;
use Flarum\ExtensionManager\Work\Resolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ResolverTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-resolver-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/project', 0775, true);
        mkdir($this->dir.'/work', 0775, true);
        file_put_contents($this->dir.'/project/composer.json', '{"require":{"acme/widget":"^1.0"}}');
    }

    protected function tearDown(): void
    {
        Tree::delete($this->dir);
    }

    /** What Composer still holds isn't freed until the shutdown functions have run, so they have next to nothing to work with. */
    public function test_a_resolve_that_ran_out_of_memory_puts_the_manifests_back_and_records_why(): void
    {
        $lock = json_encode(['packages' => [], 'padding' => str_repeat('p', 12 * 1024 * 1024)]);
        file_put_contents($this->dir.'/project/composer.lock', $lock);

        exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', dirname(__DIR__).'/fixtures/resolve-out-of-memory.php', $this->dir.'/project', $this->dir.'/work',
        ])).' 2>&1', $output, $code);

        $this->assertSame(255, $code, implode("\n", $output));
        $this->assertSame('{"require":{"acme/widget":"^1.0"}}', file_get_contents($this->dir.'/project/composer.json'));
        $this->assertTrue($lock === file_get_contents($this->dir.'/project/composer.lock'), 'composer.lock was left as Composer had half-written it');
        $this->assertSame('memory', json_decode((string) file_get_contents($this->dir.'/work/resolve.attempt.json'), true)['stopped'] ?? null);
    }

    /** `composer remove --no-install` does what was asked and then exits 1, as the package is still in vendor/. */
    public function test_a_removal_that_happened_is_accepted_whatever_the_exit_code(): void
    {
        $note = $this->remove(['acme/widget', 'acme/other'], ['acme/widget'], ['acme/other']);

        $this->assertStringContainsString('acme/widget', $note);
    }

    /** @param list<string> $requested */
    #[DataProvider('failedRemovals')]
    public function test_a_removal_that_did_not_happen_fails_with_composers_words(array $requested, array $left): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Removal failed');

        $this->remove(['acme/widget', 'acme/other'], $requested, $left);
    }

    /** @return iterable<string,array{list<string>, list<string>}> */
    public static function failedRemovals(): iterable
    {
        yield 'only one of two went' => [['acme/widget', 'acme/other'], ['acme/other']];
        yield 'none went' => [['acme/widget'], ['acme/widget', 'acme/other']];
        yield 'it was never there' => [['acme/missing'], ['acme/widget', 'acme/other']];
        yield 'nothing was asked for' => [[], ['acme/other']];
    }

    /**
     * @param list<string> $before
     * @param list<string> $requested
     * @param list<string> $left
     */
    private function remove(array $before, array $requested, array $left): string
    {
        $lock = fn (array $names): string => (string) json_encode(['packages' => array_map(fn (string $name): array => ['name' => $name, 'version' => '1.0.0'], $names)]);
        file_put_contents($this->dir.'/project/composer.lock', $lock($before));

        $translator = EnglishTranslator::make();
        $composer = new class($translator, $this->dir.'/project', __FILE__, $this->dir.'/home') extends ComposerRunner {
            public string $lock = '';

            public function inProcess(): bool
            {
                return false;
            }

            public function run(array $args, int $timeout = 600): array
            {
                file_put_contents($this->installPath.'/composer.lock', $this->lock);

                return ['code' => 1, 'output' => 'Removal failed'];
            }
        };
        $composer->lock = $lock($left);

        return (new Resolver(
            $translator,
            $this->dir.'/project',
            $this->dir.'/work',
            $composer,
            new PlanFile($translator, $this->dir.'/work'),
            new PinnedRequirements($translator, $this->dir.'/project/composer.json', $requested),
            $requested,
            'remove',
        ))->resolve();
    }
}
