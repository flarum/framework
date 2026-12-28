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
use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Console\AfterUpdateCommand;
use Flarum\ExtensionManager\Host\PhpBinary;
use Flarum\ExtensionManager\Run\NotYet;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Fetcher;
use PHPUnit\Framework\TestCase;

final class AfterUpdateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-after-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/project/vendor', 0775, true);
        mkdir($this->dir.'/work', 0775, true);
    }

    protected function tearDown(): void
    {
        Tree::delete($this->dir);
    }

    public function test_each_command_the_code_on_disk_registers_gets_a_step_of_its_own(): void
    {
        $this->flarum(['acme:purge', 'acme:warm']);

        $this->assertSame([true, 'Ran acme:purge.'], $this->next());
        $this->assertSame(['acme:purge --no-interaction'], $this->ran());
        $this->assertSame([false, 'Ran acme:warm.'], $this->next());
        $this->assertSame(['acme:purge --no-interaction', 'acme:warm --no-interaction'], $this->ran());
    }

    public function test_nothing_registered_is_nothing_run(): void
    {
        $this->flarum([]);

        $this->assertSame([false, 'No other extension has anything left to run.'], $this->next());
        $this->assertSame([], $this->ran());
    }

    /** Written to stderr, which arrives after what was written to stdout before it. */
    public function test_warnings_around_the_list_do_not_hide_it(): void
    {
        $this->flarum(['acme:purge'], 'fwrite(STDERR, "PHP Warning: before\n");', 'fwrite(STDERR, "PHP Warning: after\n"); echo "[1]\n";');

        $this->assertSame([false, 'Ran acme:purge.'], $this->next());
    }

    public function test_a_failed_command_is_reported_and_the_next_one_still_runs(): void
    {
        $this->flarum(['acme:fails', 'acme:warm']);

        [$more, $note] = $this->next();

        $this->assertTrue($more);
        $this->assertStringContainsString('acme:fails failed. The update is still in place.', $note);
        $this->assertStringContainsString('the CDN said no', $note);
        $this->assertNotFalse(json_encode($note), 'the run could not be saved with it');
        $this->assertSame([false, 'Ran acme:warm.'], $this->next());
    }

    public function test_a_command_the_host_cut_off_is_not_started_again(): void
    {
        $this->flarum(['acme:slow', 'acme:warm']);
        $this->progress('{"commands":["acme:slow","acme:warm"],"finished":{"acme:slow":false}}');

        [$more, $note] = $this->next();

        $this->assertTrue($more);
        $this->assertStringContainsString('acme:slow was started, but the update was interrupted', $note);
        $this->assertSame([false, 'Ran acme:warm.'], $this->next());
        $this->assertSame(['acme:warm --no-interaction'], $this->ran());
    }

    /** The host can end the request before the run records the last one, and a failed health check can be retried. */
    public function test_repeating_the_step_after_the_last_command_starts_nothing(): void
    {
        $this->flarum(['acme:purge']);
        $this->next();

        $this->assertSame([false, 'No other extension has anything left to run.'], $this->next());
        $this->assertCount(1, $this->ran());
    }

    public function test_progress_that_cannot_be_read_is_not_taken_for_none(): void
    {
        $this->flarum(['acme:purge']);
        $this->progress('{"comm');

        [$more, $note] = $this->next();

        $this->assertFalse($more);
        $this->assertStringContainsString('after-update.json could not be read', $note);
        $this->assertSame([], $this->ran());
    }

    public function test_a_command_whose_start_cannot_be_recorded_is_not_started(): void
    {
        $this->flarum(['acme:purge', 'acme:warm']);
        mkdir($this->dir.'/work/after-update.json.new');

        [$more, $note] = $this->next();

        $this->assertFalse($more);
        $this->assertStringContainsString('could not be written', $note);
        $this->assertSame([], $this->ran());
    }

    public function test_a_console_that_cannot_answer_does_not_fail_the_update(): void
    {
        file_put_contents($this->dir.'/project/flarum', '<?php echo "Something broke"; exit(1);');

        [$more, $note] = $this->next();

        $this->assertFalse($more);
        $this->assertStringContainsString('could not be found out. The update is still in place.', $note);
        $this->assertStringContainsString('Something broke', $note);
    }

    /**
     * A forum's console that registers these commands.
     *
     * @param list<string> $commands
     */
    private function flarum(array $commands, string $before = '', string $after = ''): void
    {
        file_put_contents($this->dir.'/project/flarum', '<?php
            if ($argv[1] === "extension-manager:after-update") { '.$before.' echo '.var_export(AfterUpdateCommand::ANSWER.json_encode($commands), true).', "\n"; '.$after.' exit(0); }
            file_put_contents(__DIR__."/ran", implode(" ", array_slice($argv, 1))."\n", FILE_APPEND);
            if ($argv[1] === "acme:fails") { echo "the CDN said no \xff"; exit(1); }');
    }

    private function progress(string $json): void
    {
        file_put_contents($this->dir.'/work/after-update.json', $json);
    }

    /** @return list<string> */
    private function ran(): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($this->dir.'/project/ran'))));
    }

    /** @return array{0: bool, 1: string} whether there are more, and the note */
    private function next(): array
    {
        $translator = EnglishTranslator::make();
        $journal = new Journal($translator, $this->dir.'/work/journal.jsonl');
        $php = new PhpBinary($translator, PHP_BINARY, null, '', null, PHP_BINARY, 'cli', '');

        $steps = new ComposerSteps(
            $translator,
            $this->dir.'/project',
            $this->dir.'/work',
            (new ComposerRunner($translator, $this->dir.'/project', __FILE__, $this->dir.'/home'))->withPhp($php),
            new Fetcher($translator, new \GuzzleHttp\Client(), $this->dir.'/work/staging'),
            new Applier($translator, $this->dir.'/project/vendor', $this->dir.'/work/staging', $this->dir.'/work/trash', $journal),
            $journal,
            new \GuzzleHttp\Client(),
        );

        try {
            return [false, (string) $steps->doItem('finalise', 'other extensions', Run::start('r1', time()))];
        } catch (NotYet $more) {
            return [true, $more->getMessage()];
        }
    }
}
