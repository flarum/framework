<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Composer\Semver\Semver;
use Flarum\ExtensionManager\Apply\Applier;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\ExtensionManager\Work\Fetcher;
use Flarum\ExtensionManager\Work\PinnedRequirements;
use PHPUnit\Framework\TestCase;

/**
 * What an update is allowed to move, and what it says when it moves nothing.
 *
 * Both of these were found by running a real update on a real forum and
 * reading what happened, not from the code.
 */
final class UpdateScopeTest extends TestCase
{
    private string $dir;

    private RecordingComposer $composer;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-scope-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/work', 0775, true);
    }

    protected function tearDown(): void
    {
        Tree::delete($this->dir);
    }

    /**
     * `--with-all-dependencies` also updates ROOT requirements.
     *
     * Asking the Extension Manager to update two extensions on ernestdefoe.online moved
     * TWENTY-FIVE packages — the whole illuminate stack, commonmark, monolog —
     * and did not move either extension. Nobody chose that, and on a forum that
     * had just been deliberately pinned it was exactly what the pinning existed
     * to prevent.
     */
    public function test_an_update_does_not_move_root_requirements(): void
    {
        $this->plan(['require' => ['a/one' => '^1.0']], ['a/one']);

        $this->assertSame(['update', 'a/one', '--with-dependencies', '--no-install'], $this->composer->ran);
    }

    /** Core can conflict with a bundled extension's older release, which Composer leaves locked unless it is named. */
    public function test_an_update_of_flarum_may_move_its_bundled_extensions(): void
    {
        $this->plan(['require' => ['flarum/core' => '^2.0']], ['flarum/core', 'a/one']);

        $this->assertSame(['update', 'flarum/core', 'a/one', 'flarum/*', '--with-dependencies', '--no-install'], $this->composer->ran);
    }

    /** Composer exits 0 without moving a Flarum that something holds back. Asked for that version by name, it refuses and says why. */
    public function test_an_update_of_flarum_asks_for_the_version_that_was_offered(): void
    {
        $this->plan(['require' => ['flarum/core' => '^2.0']], ['flarum/core'], 'v2.1.2');

        $this->assertSame(['update', 'flarum/core', 'flarum/*', '--with-dependencies', '--no-install', '--with=flarum/core:v2.1.2'], $this->composer->ran);
    }

    public function test_a_flarum_that_cannot_reach_that_version_stops_the_run_and_says_why(): void
    {
        $why = 'flarum/core v2.1.2 conflicts with flarum/tags v2.1.1.';

        try {
            $this->plan(['require' => ['flarum/core' => '^2.0', 'flarum/tags' => '2.1.1']], ['flarum/core'], 'v2.1.2', ['code' => 2, 'output' => $why]);
            $this->fail('The run went on without updating Flarum.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Flarum is still on v2.1.1', $e->getMessage());
            $this->assertStringContainsString('v2.1.2', $e->getMessage());
            $this->assertStringContainsString($why, $e->getMessage());
        }
    }

    /** Composer refuses a `--with` outside the requirement, which would keep 2.1.3 from this forum once 2.2.0 is out. */
    public function test_a_forum_kept_on_one_minor_version_still_gets_its_patches(): void
    {
        $note = $this->plan(['require' => ['flarum/core' => '~2.1.0']], ['flarum/core'], 'v2.2.0', moveCoreTo: 'v2.1.3');

        $this->assertNotContains('--with=flarum/core:v2.2.0', $this->composer->ran);
        $this->assertStringContainsString('v2.1.1 → v2.1.3', $note);
        $this->assertStringContainsString('requires flarum/core at ~2.1.0, which does not allow v2.2.0', $note);
    }

    public function test_a_flarum_its_own_requirement_keeps_in_place_stops_the_run(): void
    {
        $this->expectExceptionMessage('requires flarum/core at 2.1.1, which does not allow v2.1.2');

        $this->plan(['require' => ['flarum/core' => '2.1.1']], ['flarum/core'], 'v2.1.2');
    }

    /**
     * A forum gets a fix to how Flarum is updated only by updating this
     * extension first, so a patch release can't require the Flarum it ships with.
     */
    public function test_it_can_be_installed_before_flarum_is_updated(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true);

        $this->assertTrue(Semver::satisfies('2.2.0', $composer['require']['flarum/core']));
    }

    /**
     * "Everything is already at the newest version it can be" is true and
     * useless when a pin is the reason.
     *
     * edonline pinned page-builder to 3.5.1. The check correctly said 3.6.0
     * exists. Pressing Update ran a resolve that could not move it, reported
     * Finished, and left the card still offering the update — with nothing
     * anywhere saying why. The next thing somebody does is press it again.
     */
    public function test_it_names_the_pin_that_blocked_the_update(): void
    {
        $message = $this->whyNothingMoved(
            ['require' => ['ernestdefoe/page-builder' => '3.5.1']],
            ['ernestdefoe/page-builder']
        );

        $this->assertStringContainsString('page-builder is pinned to 3.5.1', $message);
        $this->assertStringContainsString('cannot be installed until that requirement is changed', $message);
    }

    public function test_an_update_that_moves_nothing_says_so_in_the_run(): void
    {
        $note = $this->plan(['require' => ['ernestdefoe/page-builder' => '3.5.1']], ['ernestdefoe/page-builder']);

        $this->assertStringContainsString('page-builder is pinned to 3.5.1', $note);
    }

    public function test_a_range_is_not_reported_as_a_pin(): void
    {
        foreach (['^3.5', '~3.5.1', '*', '>=3.0 <4.0'] as $constraint) {
            $message = $this->whyNothingMoved(
                ['require' => ['ernestdefoe/page-builder' => $constraint]],
                ['ernestdefoe/page-builder']
            );

            $this->assertStringContainsString(
                'already at the newest version',
                $message,
                "A '$constraint' constraint genuinely can be already-newest."
            );
        }
    }

    /** A `v` prefix is still a pin. */
    public function test_a_v_prefixed_exact_version_is_a_pin(): void
    {
        $message = $this->whyNothingMoved(
            ['require' => ['ernestdefoe/importer' => 'v0.3.1']],
            ['ernestdefoe/importer']
        );

        $this->assertStringContainsString('importer is pinned to v0.3.1', $message);
    }

    public function test_several_pins_are_all_named(): void
    {
        $message = $this->whyNothingMoved(
            ['require' => ['a/one' => '1.0.0', 'a/two' => '2.0.0']],
            ['a/one', 'a/two']
        );

        $this->assertStringContainsString('a/one is pinned to 1.0.0', $message);
        $this->assertStringContainsString('a/two is pinned to 2.0.0', $message);
    }

    private function whyNothingMoved(array $composerJson, array $requested): string
    {
        file_put_contents($this->dir.'/composer.json', json_encode($composerJson));

        return (new PinnedRequirements(EnglishTranslator::make(), $this->dir.'/composer.json', $requested))->whyNothingMoved();
    }

    /** The plan phase of an update that changes nothing, or that Composer refuses with $answer. */
    private function plan(array $composerJson, array $requested, ?string $core = null, array $answer = ['code' => 0, 'output' => ''], ?string $moveCoreTo = null): string
    {
        file_put_contents($this->dir.'/composer.json', json_encode($composerJson));
        file_put_contents($this->dir.'/composer.lock', '{"packages":[{"name":"flarum/core","version":"v2.1.1"}]}');
        $translator = EnglishTranslator::make();
        $journal = new Journal($translator, $this->dir.'/journal.jsonl');
        $this->composer = new RecordingComposer($translator, $this->dir, __FILE__, $this->dir.'/home');
        $this->composer->answer = $answer;
        $this->composer->moveCoreTo = $moveCoreTo;

        return (string) (new ComposerSteps(
            $translator,
            $this->dir,
            $this->dir.'/work',
            $this->composer,
            new Fetcher($translator, new \GuzzleHttp\Client(), $this->dir.'/work/staging'),
            new Applier($translator, $this->dir.'/vendor', $this->dir.'/work/staging', $this->dir.'/work/trash', $journal),
            $journal,
            new \GuzzleHttp\Client(),
            $requested,
            core: $core,
        ))->doItem('plan', 'work out what changes', Run::start('r1', time()));
    }
}

/** Gives its answer, moves nothing but Flarum itself, and keeps what it was asked. */
class RecordingComposer extends ComposerRunner
{
    /** @var list<string> */
    public array $ran = [];

    /** @var array{code:int, output:string} */
    public array $answer;

    public ?string $moveCoreTo = null;

    public function inProcess(): bool
    {
        return false;
    }

    public function run(array $args, int $timeout = 600): array
    {
        $this->ran = $args;

        if ($this->moveCoreTo !== null) {
            file_put_contents($this->installPath.'/composer.lock', json_encode(['packages' => [
                ['name' => 'flarum/core', 'version' => $this->moveCoreTo, 'dist' => ['type' => 'zip', 'url' => 'https://example.test/core.zip']],
            ]]));
        }

        return $this->answer;
    }
}
