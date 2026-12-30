<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Plan\CoreUpgrade;
use PHPUnit\Framework\TestCase;

/**
 * The rule these protect: the question "what would upgrading Flarum do to my
 * extensions" is answered BEFORE anything is pressed, per extension, by name.
 *
 * Composer's answer to the same question is a refusal at the end of a long wait,
 * written in terms of packages and version constraints, from which somebody then
 * has to work out which of their thirty extensions is the problem.
 */
final class CoreUpgradeTest extends TestCase
{
    private function ext(string $name, string $version, ?string $requires): array
    {
        $row = ['name' => $name, 'version' => $version, 'type' => 'flarum-extension'];

        if ($requires !== null) {
            $row['require'] = ['flarum/core' => $requires];
        }

        return $row;
    }

    public function test_the_lock_alone_answers_for_extensions_that_already_fit(): void
    {
        /*
         * The important property is not the verdict, it is that NOTHING was
         * asked. Doing one Packagist call per extension took 28 seconds against
         * a real forum's 58 extensions — an endpoint that cannot finish inside
         * thirty seconds, built into the screen whose whole promise is that
         * nothing takes longer than one request.
         */
        $r = (new CoreUpgrade())->preflight([
            $this->ext('acme/a', '2.0.0', '^2.0'),
            $this->ext('acme/b', '1.4.0', '^1.8 || ^2.0'),
        ], '2.1.0');

        $this->assertSame([], $r['pending'], 'nothing that fits should cost a network call');
        $this->assertSame(0, $r['blocked']);
        $this->assertSame(['ready', 'ready'], array_column($r['verdicts'], 'state'));
    }

    /** Tags 2.1.1 says it runs on 2.1.2, and Flarum 2.1.2 says it doesn't run with Tags 2.1.1. */
    public function test_an_extension_the_new_core_refuses_moves_with_it(): void
    {
        $r = (new CoreUpgrade())->preflight([
            $this->ext('flarum/tags', 'v2.1.1', '^2.1.1'),
            $this->ext('flarum/flags', 'v2.1.1', '^2.1.1'),
        ], '2.1.2', ['flarum/tags' => '<2.1.2'], ['flarum/tags' => 'v2.1.2']);

        $this->assertSame([], $r['pending'], 'the update check has answered already');
        $this->assertSame([1, 0], [$r['updating'], $r['blocked']]);
        $this->assertSame(['flarum/tags' => 'needs-update', 'flarum/flags' => 'ready'], array_column($r['verdicts'], 'state', 'package'));
        $this->assertSame('v2.1.2', $r['verdicts'][0]['to']);
    }

    public function test_a_refused_extension_without_a_release_that_goes_with_the_new_core_blocks_it(): void
    {
        $r = (new CoreUpgrade())->preflight(
            [$this->ext('acme/none', '2.1.1', '^2.0'), $this->ext('acme/not-asked', '2.1.1', '^2.0')],
            '2.1.2',
            ['acme/none' => '<2.1.3', 'acme/not-asked' => '<2.1.3'],
            ['acme/none' => null],
            ['acme/none' => '2.1.1'],
        );

        $this->assertSame([], $r['pending']);
        $this->assertSame(['acme/none' => 'blocked', 'acme/not-asked' => 'unknown'], array_column($r['verdicts'], 'state', 'package'));
        $this->assertSame(['<2.1.3', '<2.1.3'], array_column($r['verdicts'], 'refused'));
        $this->assertNull($r['verdicts'][0]['pinned'], 'raising the pin would not help');
    }

    public function test_a_refused_extension_held_at_an_exact_version_blocks_the_new_core(): void
    {
        $core = new CoreUpgrade();
        $lock = [$this->ext('flarum/tags', 'v2.1.1', '^2.1.1')];

        foreach ([['flarum/tags' => 'v2.1.2'], []] as $along) {
            $r = $core->preflight($lock, '2.1.2', ['flarum/tags' => '<2.1.2'], $along, ['flarum/tags' => 'v2.1.1']);

            $this->assertSame(1, $r['blocked']);
            $this->assertSame('v2.1.1', $r['verdicts'][0]['pinned']);
        }
    }

    /** It moves with core like an extension does, so the screen has to name it. */
    public function test_a_library_has_a_row_only_when_the_new_core_refuses_it(): void
    {
        $lock = [['name' => 'acme/library', 'version' => '1.0.0', 'type' => 'library']];

        $this->assertSame([], (new CoreUpgrade())->preflight($lock, '2.1.2')['verdicts']);
        $this->assertSame(
            ['acme/library' => 'unknown'],
            array_column((new CoreUpgrade())->preflight($lock, '2.1.2', ['acme/library' => '<2'])['verdicts'], 'state', 'package')
        );
    }

    public function test_a_core_refuses_by_version_and_never_a_named_branch(): void
    {
        $this->assertTrue(CoreUpgrade::refuses('<2.1.2', 'v2.1.1'));
        $this->assertFalse(CoreUpgrade::refuses('<2.1.2', 'v2.1.2'));
        $this->assertFalse(CoreUpgrade::refuses('<2.1.2', 'v2.1.2-beta.1'), "as Composer reads it: a prerelease isn't below its release");
        $this->assertFalse(CoreUpgrade::refuses('<2.1.2', 'dev-main'));
        $this->assertFalse(CoreUpgrade::refuses('<2.1.2', '2.x-dev'));
        $this->assertTrue(CoreUpgrade::refuses('<2.1.2', '2.0.x-dev'), 'a numbered branch is compared');
        $this->assertFalse(CoreUpgrade::refuses(null, 'v2.1.1'));
        $this->assertFalse(CoreUpgrade::refuses('not a version', 'v2.1.1'));
    }

    public function test_extensions_that_do_not_fit_are_handed_back_to_be_asked_about(): void
    {
        $r = (new CoreUpgrade())->preflight([
            $this->ext('acme/old', '1.0.0', '^1.8'),
            $this->ext('acme/fine', '2.0.0', '^2.0'),
        ], '2.1.0');

        $this->assertSame(['acme/old'], $r['pending']);
        $this->assertSame('unknown', $r['verdicts'][0]['state'], 'unresolved is unknown, never assumed');
    }

    public function test_a_newer_release_that_fits_means_the_extension_comes_along(): void
    {
        $core = new CoreUpgrade();
        $r = $core->preflight([$this->ext('acme/old', '1.0.0', '^1.8')], '2.1.0');

        $merged = $core->merge($r['verdicts'], [
            'acme/old' => ['compatible' => true, 'version' => '2.3.0', 'stability' => 'stable'],
        ]);

        $this->assertSame('needs-update', $merged['verdicts'][0]['state']);
        $this->assertSame('2.3.0', $merged['verdicts'][0]['to']);
        $this->assertSame(1, $merged['updating']);
        $this->assertSame(0, $merged['blocked']);
    }

    public function test_nothing_published_that_fits_is_what_stops_the_upgrade(): void
    {
        $core = new CoreUpgrade();
        $r = $core->preflight([$this->ext('acme/old', '1.0.0', '^1.8')], '2.1.0');

        $merged = $core->merge($r['verdicts'], [
            'acme/old' => ['compatible' => false, 'requires' => '^1.8'],
        ]);

        $this->assertSame('blocked', $merged['verdicts'][0]['state']);
        $this->assertSame('^1.8', $merged['verdicts'][0]['requires'], 'and it says what it wanted');
        $this->assertSame(1, $merged['blocked']);
    }

    public function test_a_package_nobody_could_check_stays_unknown_and_is_not_called_blocked(): void
    {
        /*
         * "Not on Packagist" is not "incompatible". Promoting it would tell
         * somebody their upgrade is impossible when it may be fine — worse than
         * saying nothing, because they would believe it and stop.
         */
        $core = new CoreUpgrade();
        $r = $core->preflight([$this->ext('acme/private', '1.0.0', '^1.8')], '2.1.0');

        $merged = $core->merge($r['verdicts'], [
            'acme/private' => ['compatible' => null, 'version' => null, 'requires' => null],
        ]);

        $this->assertSame('unknown', $merged['verdicts'][0]['state']);
        $this->assertSame(0, $merged['blocked']);
    }

    public function test_what_stops_you_is_listed_first(): void
    {
        // The list exists to answer "what stops me". Two blockers buried among
        // thirty ready rows in alphabetical order is the same as no answer.
        $core = new CoreUpgrade();
        $r = $core->preflight([
            $this->ext('acme/aaa', '2.0.0', '^2.0'),
            $this->ext('acme/zzz', '1.0.0', '^1.8'),
            $this->ext('acme/mmm', '1.0.0', '^1.8'),
        ], '2.1.0');

        $merged = $core->merge($r['verdicts'], [
            'acme/zzz' => ['compatible' => false, 'requires' => '^1.8'],
            'acme/mmm' => ['compatible' => true, 'version' => '2.0.0'],
        ]);

        $this->assertSame(
            ['acme/zzz', 'acme/mmm', 'acme/aaa'],
            array_column($merged['verdicts'], 'package'),
            'blocked, then coming along, then already fine'
        );
    }

    public function test_things_that_are_not_extensions_are_not_in_the_list(): void
    {
        // A forum's lock holds two hundred libraries. They are not the question.
        $r = (new CoreUpgrade())->preflight([
            ['name' => 'psr/log', 'version' => '3.0.0', 'type' => 'library'],
            ['name' => 'flarum/core', 'version' => '2.0.0', 'type' => 'flarum-core'],
            $this->ext('acme/a', '2.0.0', '^2.0'),
        ], '2.1.0');

        $this->assertSame(['acme/a'], array_column($r['verdicts'], 'package'));
    }

    /**
     * Asked about, and Packagist's releases never say either. That used to
     * come back "incompatible" and block the core upgrade.
     */
    public function test_an_extension_whose_releases_never_declare_a_core_does_not_block_the_upgrade(): void
    {
        $core = new CoreUpgrade();
        $r = $core->preflight([$this->ext('acme/loose', '1.0.0', null)], '2.1.0');

        $verdict = (new \Flarum\ExtensionManager\Discover\Compatibility('2.1.0'))->verdict('acme/loose', ['packages' => ['acme/loose' => [
            ['version' => '1.1.0', 'require' => ['php' => '^8.2']],
            ['version' => '1.0.0'],
        ]]]);
        $merged = $core->merge($r['verdicts'], ['acme/loose' => $verdict]);

        $this->assertSame('unknown', $merged['verdicts'][0]['state']);
        $this->assertSame(0, $merged['blocked']);
    }

    public function test_an_extension_declaring_no_core_constraint_is_asked_about(): void
    {
        // Rare, and the honest response is to ask rather than to assume either way.
        $r = (new CoreUpgrade())->preflight([$this->ext('acme/loose', '1.0.0', null)], '2.1.0');

        $this->assertSame(['acme/loose'], $r['pending']);
        $this->assertNull($r['verdicts'][0]['requires']);
    }

    public function test_a_release_candidate_core_admits_a_caret_two_extension(): void
    {
        // Every Flarum 2 forum is on an rc today, and plain semver would call
        // 2.0.0-rc.8 less than 2.0.0 and block the lot.
        $r = (new CoreUpgrade())->preflight([$this->ext('acme/a', '1.0.0', '^2.0')], '2.0.0-rc.8');

        $this->assertSame('ready', $r['verdicts'][0]['state']);
    }
}
