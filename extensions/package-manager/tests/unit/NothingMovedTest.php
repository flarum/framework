<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Discover\AbandonedList;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\Steps;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\ComposerStepsFactory;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use PHPUnit\Framework\TestCase;

/**
 * A plan that moved nothing does not migrate, publish assets or clear
 * caches. On the live box (2026-10-13) such a run went through every finalise
 * step and looked exactly like an update that happened.
 */
final class NothingMovedTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-nothing-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/storage/extension-manager/runs/r1', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_an_empty_plan_has_nothing_to_finalise(): void
    {
        $this->plan([]);

        $this->assertSame([], $this->finaliseItems());
    }

    public function test_a_plan_that_moves_something_is_finalised(): void
    {
        $this->plan([['op' => 'replace', 'package' => 'acme/widget', 'from' => '1.0.0', 'to' => '2.0.0']]);

        $this->assertContains('migrations', $this->finaliseItems());
    }

    /** No plan written at all is not "nothing moved": the steps run as before. */
    public function test_a_run_without_a_plan_file_is_finalised(): void
    {
        $this->assertContains('caches', $this->finaliseItems());
    }

    /** A worker that picks the run up later has only the work directory to go by. */
    public function test_a_later_worker_gets_the_flarum_version_the_run_was_started_for(): void
    {
        (new WorkDir(EnglishTranslator::make(), $this->dir.'/storage', 'r1'))->remember(['flarum/core'], core: 'v2.1.2');

        $this->assertSame('v2.1.2', (new \ReflectionProperty(ComposerSteps::class, 'core'))->getValue($this->steps()));
    }

    /** @param list<array<string,string>> $changes */
    private function plan(array $changes): void
    {
        file_put_contents($this->dir.'/storage/extension-manager/runs/r1/plan.json', json_encode(['changes' => $changes]));
    }

    /** @return list<string> */
    private function finaliseItems(): array
    {
        return $this->steps()->itemsFor('finalise', Run::start('r1', time()));
    }

    private function steps(): Steps
    {
        $paths = new Paths([
            'base' => $this->dir, 'public' => $this->dir.'/public',
            'storage' => $this->dir.'/storage', 'vendor' => $this->dir.'/vendor',
        ]);

        return (new ComposerStepsFactory(EnglishTranslator::make(), $paths, new Config(['url' => 'https://example.test']), new \GuzzleHttp\Client(), fn (): AbandonedList => new \Flarum\ExtensionManager\Discover\AbandonedList()))
            ->for('r1');
    }
}
