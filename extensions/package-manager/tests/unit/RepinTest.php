<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Api\Controller\StartController;
use Flarum\ExtensionManager\Plan\Repin;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\PinnedRequirements;
use Flarum\ExtensionManager\Work\UpdateCheck;
use Flarum\ExtensionManager\Work\WorkDir;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Raising a pinned requirement so an update can actually happen.
 *
 * The whole feature exists because pressing Update on a pinned package did
 * nothing and said Finished. It edits composer.json, so every rule here is
 * about making that edit small, expected, and reversible.
 */
final class RepinTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-repin-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/extension-manager', 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/extension-manager/*') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            is_dir($f) ? @rmdir($f) : @unlink($f);
        }
        @rmdir($this->dir);
    }

    // ── what the SERVER will allow ───────────────────────────────────────────

    /**
     * The browser asks WHETHER. It never says to WHAT.
     *
     * The target comes from this site's own check, so a requirement can only be
     * moved to the version printed on the card the admin just read. A version
     * carried in the request body would be an arbitrary string from a client
     * written into composer.json.
     */
    public function test_the_target_version_comes_from_the_check_not_the_request(): void
    {
        $out = $this->repinFor(
            ['ernestdefoe/page-builder'],
            ['repin' => true, 'version' => '99.0.0', 'to' => '99.0.0'],
            ['ernestdefoe/page-builder' => '3.5.1'],
            ['ernestdefoe/page-builder' => ['from' => '3.5.1', 'to' => '3.6.0']]
        );

        $this->assertSame(['ernestdefoe/page-builder' => '3.6.0'], $out);
    }

    /**
     * A pin that names a release candidate is itself permission to install
     * one, so raising `1.0.0` to `1.1.0-RC1` would move a stable forum onto
     * a release candidate. A check saved before the update check filtered by
     * stability can still name one.
     */
    public function test_a_pin_is_never_raised_to_a_release_less_finished_than_the_forum_allows(): void
    {
        $out = $this->repinFor(
            ['a/stable', 'a/beta-forum'],
            ['repin' => true],
            ['a/stable' => '1.0.0', 'a/beta-forum' => '1.0.0'],
            ['a/stable' => ['from' => '1.0.0', 'to' => '1.1.0-RC1'], 'a/beta-forum' => ['from' => '1.0.0', 'to' => '1.1.0-RC1']],
        );

        $this->assertSame([], $out);

        $out = $this->repinFor(
            ['a/thing'],
            ['repin' => true],
            ['a/thing' => '1.0.0'],
            ['a/thing' => ['from' => '1.0.0', 'to' => '1.1.0-RC1']],
            ['minimum-stability' => 'RC'],
        );

        $this->assertSame(['a/thing' => '1.1.0-RC1'], $out, 'a forum that allows release candidates may be raised to one');
    }

    /** A pin that already names a beta allows the next beta of that package. */
    public function test_a_pin_on_a_beta_may_be_raised_to_the_next_beta(): void
    {
        $out = $this->repinFor(
            ['fof/pwa'],
            ['repin' => true],
            ['fof/pwa' => '2.0.0-beta.3'],
            ['fof/pwa' => ['from' => '2.0.0-beta.3', 'to' => '2.0.0-beta.4']],
        );

        $this->assertSame(['fof/pwa' => '2.0.0-beta.4'], $out);
    }

    /** A check saved under another core can name a release this one cannot run. */
    public function test_a_pin_is_never_raised_to_a_release_the_installed_core_cannot_run(): void
    {
        file_put_contents($this->dir.'/composer.lock', json_encode(['packages' => [['name' => 'flarum/core', 'version' => 'v2.1.0']]]));

        $out = $this->repinFor(
            ['a/needs-new', 'a/fits'],
            ['repin' => true],
            ['a/needs-new' => '1.0.0', 'a/fits' => '1.0.0'],
            ['a/needs-new' => ['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.2'], 'a/fits' => ['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.1']],
        );

        $this->assertSame(['a/fits' => '1.1.0'], $out);
    }

    /** Its own update is held against the installed core, which can't run the release that goes with the newer one. */
    public function test_a_package_the_newer_core_refuses_is_raised_only_together_with_core(): void
    {
        file_put_contents($this->dir.'/composer.lock', json_encode(['packages' => array_map(
            fn (string $name): array => ['name' => $name, 'version' => 'v2.1.0', 'type' => 'flarum-extension'],
            ['flarum/core', 'flarum/tags', 'acme/none', 'acme/by-hand']
        )]));
        $pins = ['flarum/tags' => 'v2.1.0', 'acme/none' => 'v2.1.0', 'acme/by-hand' => 'v2.1.2'];
        $updates = [
            'flarum/core' => [
                'from' => 'v2.1.0', 'to' => 'v2.1.2',
                'conflict' => ['flarum/tags' => '<2.1.2', 'acme/none' => '<2.1.2', 'acme/by-hand' => '<2.1.2'],
                'along' => ['flarum/tags' => 'v2.1.2', 'acme/none' => null, 'acme/by-hand' => 'v2.1.3'],
            ],
            'flarum/tags' => ['from' => 'v2.1.0', 'to' => 'v2.1.1'],
            // Newer, and refused by that core as well.
            'acme/none' => ['from' => 'v2.1.0', 'to' => 'v2.1.1'],
        ];

        $this->assertSame(['flarum/tags' => 'v2.1.2'], $this->repinFor(['flarum/core', ...array_keys($pins)], ['repin' => true], $pins, $updates));
        $this->assertSame(['flarum/tags' => 'v2.1.1'], $this->repinFor(['flarum/tags'], ['repin' => true], $pins, $updates));

        $repin = new Repin($this->dir.'/composer.json', new UpdateCheck($this->dir.'/extension-manager/updates.json', new \GuzzleHttp\Client()));
        $this->assertSame(['flarum/tags' => 'v2.1.0'], $repin->pinned(['flarum/core', ...array_keys($pins)]), 'not one raised by hand, nor one without a release to raise it to');
    }

    /** Whatever leaves out the release that goes with the newer core is in the way. Only an exact version in `require` can be raised. */
    #[TestWith(['v2.1.1', 'v2.1.2'])]
    #[TestWith(['=2.1.1', '2.1.2'])]
    #[TestWith(['=v2.1.1', 'v2.1.2'])]
    #[TestWith(['=2.1', '2.1.2'])]
    #[TestWith(['v2.1.1', null, 'require-dev'])]
    #[TestWith(['>=2.1.0 <2.1.2', null])]
    #[TestWith(['~2.1.0 !=2.1.2', null, 'require-dev'])]
    public function test_a_requirement_that_leaves_out_the_release_for_the_newer_core_holds_the_package(string $requirement, ?string $raised, string $section = 'require'): void
    {
        $repin = $this->beforeANewerCore([$section => ['flarum/tags' => $requirement]]);

        $this->assertSame(['flarum/tags' => $requirement], $repin->held(['flarum/core', 'flarum/tags']));
        $this->assertSame($raised === null ? [] : ['flarum/tags' => $raised], $repin->targetsFor(['flarum/core', 'flarum/tags']));
        $this->assertSame([], $repin->held(['flarum/tags']), 'only together with Flarum');
    }

    /** The last two are not the newest release, and were chosen by somebody. */
    #[TestWith(['^2.1'])]
    #[TestWith(['*'])]
    #[TestWith(['self.version'])]
    #[TestWith(['v2.1.3'])]
    #[TestWith(['=2.1.3'])]
    public function test_a_requirement_that_admits_the_release_or_cannot_be_read_holds_nothing(string $requirement): void
    {
        $repin = $this->beforeANewerCore(['require' => ['flarum/tags' => $requirement]]);

        $this->assertSame([], $repin->held(['flarum/core', 'flarum/tags']));
        $this->assertSame([], $repin->pinned(['flarum/core', 'flarum/tags']));
    }

    /** What an update says when nothing moved names the same exact versions. */
    public function test_nothing_moved_names_a_pin_written_with_an_equals_sign(): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode(['require' => ['a/pinned' => '=1.0.0', 'a/range' => '^1.0']]));

        $this->assertStringContainsString('a/pinned is pinned to =1.0.0', (new PinnedRequirements(EnglishTranslator::make(), $this->dir.'/composer.json', ['a/pinned', 'a/range']))->whyNothingMoved());
    }

    public function test_nothing_is_raised_unless_it_was_asked_for(): void
    {
        $out = $this->repinFor(
            ['ernestdefoe/page-builder'],
            [],
            ['ernestdefoe/page-builder' => '3.5.1'],
            ['ernestdefoe/page-builder' => ['from' => '3.5.1', 'to' => '3.6.0']]
        );

        $this->assertSame([], $out);
    }

    /** A range is a decision nobody asked to change. */
    public function test_a_range_constraint_is_never_rewritten(): void
    {
        foreach (['^3.5', '~3.5.1', '*', 'dev-main'] as $constraint) {
            $out = $this->repinFor(
                ['ernestdefoe/page-builder'],
                ['repin' => true],
                ['ernestdefoe/page-builder' => $constraint],
                ['ernestdefoe/page-builder' => ['from' => '3.5.1', 'to' => '3.6.0']]
            );

            $this->assertSame([], $out, "'$constraint' must be left alone.");
        }
    }

    /** A package with no newer version has nothing to be raised to. */
    public function test_a_package_the_check_knows_nothing_about_is_left_alone(): void
    {
        $out = $this->repinFor(['a/thing'], ['repin' => true], ['a/thing' => '1.0.0'], []);

        $this->assertSame([], $out);
    }

    /**
     * A forum that writes `v0.3.1` gets `v0.3.2`. A constraint that suddenly
     * changes shape reads as something nobody did on purpose.
     */
    public function test_it_keeps_the_sites_own_spelling(): void
    {
        $out = $this->repinFor(
            ['ernestdefoe/importer'],
            ['repin' => true],
            ['ernestdefoe/importer' => 'v0.3.1'],
            ['ernestdefoe/importer' => ['from' => 'v0.3.1', 'to' => '0.3.2']]
        );

        $this->assertSame(['ernestdefoe/importer' => 'v0.3.2'], $out);
    }

    // ── what the RUN actually writes ─────────────────────────────────────────

    public function test_it_raises_only_the_requirement_it_was_given(): void
    {
        $before = ['require' => ['a/pinned' => '1.0.0', 'b/other' => '2.0.0']];
        $after = $this->raise($before, ['a/pinned' => '1.1.0'], ['a/pinned']);

        $this->assertSame('1.1.0', $after['require']['a/pinned']);
        $this->assertSame('2.0.0', $after['require']['b/other'], 'Nothing else may be touched.');
    }

    /**
     * Even with permission, only a package this run was asked about. A repin
     * map that named something else would otherwise edit a requirement the
     * admin never saw.
     */
    public function test_it_ignores_a_package_this_run_was_not_asked_about(): void
    {
        $before = ['require' => ['a/pinned' => '1.0.0']];
        $after = $this->raise($before, ['a/pinned' => '1.1.0'], ['something/else']);

        $this->assertSame('1.0.0', $after['require']['a/pinned']);
    }

    /**
     * It raises to an EXACT version, never to a range. A site that pinned
     * 3.5.1 deliberately stays pinned at 3.6.0 — quietly converting it to ^3.6
     * would hand back the drift the pin existed to stop.
     */
    public function test_the_requirement_stays_exact_afterwards(): void
    {
        $after = $this->raise(['require' => ['a/pinned' => '3.5.1']], ['a/pinned' => '3.6.0'], ['a/pinned']);

        $this->assertSame('3.6.0', $after['require']['a/pinned']);
        $this->assertDoesNotMatchRegularExpression('/[\^~*]/', $after['require']['a/pinned']);
    }

    public function test_a_package_the_site_does_not_require_is_not_added(): void
    {
        $after = $this->raise(['require' => []], ['a/pinned' => '1.1.0'], ['a/pinned']);

        $this->assertArrayNotHasKey('a/pinned', $after['require']);
    }

    // ── and that the permission actually travels ─────────────────────────────

    /**
     * A run outlives the request that started it, so the permission has to be
     * on disk with the package list. A worker picking this up an hour later must
     * raise the requirement the admin was SHOWN, not recompute it from a check
     * that may have been refreshed since.
     */
    public function test_the_permission_survives_being_written_down(): void
    {
        $work = new WorkDir(EnglishTranslator::make(), $this->dir, 'r-test');
        $work->create()->remember(['a/pinned'], 'update', ['a/pinned' => '1.1.0']);

        $this->assertSame(['a/pinned'], (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-test'))->requested());
        $this->assertSame(['a/pinned' => '1.1.0'], (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-test'))->repin());
    }

    /** An older run, written before this existed, must simply have none. */
    public function test_a_run_recorded_without_a_permission_raises_nothing(): void
    {
        $work = new WorkDir(EnglishTranslator::make(), $this->dir, 'r-old');
        $work->create()->remember(['a/pinned'], 'update');

        $this->assertSame([], (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-old'))->repin());
    }

    /**
     * And the factory hands it to the steps.
     *
     * Twice today a correct piece of code sat unreached because nothing passed
     * it in — the health check for its whole life, and the pin explanation for
     * the length of one commit. Testing the rule is not testing that the rule
     * runs.
     */
    public function test_the_factory_passes_the_permission_to_the_steps(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/src/Work/ComposerStepsFactory.php');

        $this->assertIsString($source);
        $this->assertStringContainsString(
            '$workDir->repin()',
            $source,
            'The steps would be built with no permission, so every repin would silently do nothing.'
        );
    }

    /** And the controller records it when the run starts. */
    public function test_the_controller_records_the_permission(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/src/Api/Controller/StartController.php');

        $this->assertIsString($source);
        // Nightly targets come from Plan\Nightly; every other run still asks repinFor().
        $this->assertMatchesRegularExpression('/start\(\$packages, .*\$mode, \$nightly \?\? \$this->repinFor\(/', (string) $source);
        $this->assertStringContainsString('->remember($packages, $mode, $repin)', (string) file_get_contents(dirname(__DIR__, 2).'/src/Run/RunStarter.php'));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return array<string,string> */
    /** @param array<string,mixed> $composerJson the rest of composer.json */
    private function repinFor(array $packages, array $body, array $require, array $updates, array $composerJson = []): array
    {
        file_put_contents($this->dir.'/composer.json', json_encode(['require' => $require] + $composerJson));
        file_put_contents($this->dir.'/extension-manager/updates.json', json_encode([
            'checkedAt' => time(), 'updates' => $updates, 'uncheckable' => [], 'tracking' => [],
        ]));

        $reflection = new ReflectionClass(StartController::class);
        $controller = $reflection->newInstanceWithoutConstructor();

        $paths = new \Flarum\Foundation\Paths([
            'base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir, 'vendor' => $this->dir,
        ]);
        $reflection->getProperty('paths')->setValue($controller, $paths);
        $reflection->getProperty('updates')->setValue($controller, new UpdateCheck($this->dir.'/extension-manager/updates.json', new \GuzzleHttp\Client()));

        return $reflection->getMethod('repinFor')->invoke($controller, $packages, $body, 'update');
    }

    /** @param array<string,array<string,string>> $composerJson */
    private function beforeANewerCore(array $composerJson): Repin
    {
        file_put_contents($this->dir.'/composer.json', json_encode($composerJson));
        file_put_contents($this->dir.'/composer.lock', json_encode(['packages' => [['name' => 'flarum/core', 'version' => 'v2.1.1'], ['name' => 'flarum/tags', 'version' => 'v2.1.1']]]));
        file_put_contents($this->dir.'/extension-manager/updates.json', json_encode(['checkedAt' => time(), 'updates' => [
            'flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2', 'conflict' => ['flarum/tags' => '<2.1.2'], 'along' => ['flarum/tags' => '2.1.2']],
        ]]));

        return new Repin($this->dir.'/composer.json', new UpdateCheck($this->dir.'/extension-manager/updates.json', new \GuzzleHttp\Client()));
    }

    /** @return array<string,mixed> the composer.json as it is left */
    private function raise(array $composerJson, array $repin, array $requested): array
    {
        file_put_contents($this->dir.'/composer.json', json_encode($composerJson));

        (new PinnedRequirements(EnglishTranslator::make(), $this->dir.'/composer.json', $requested, $repin))->raise();

        return json_decode((string) file_get_contents($this->dir.'/composer.json'), true);
    }
}
