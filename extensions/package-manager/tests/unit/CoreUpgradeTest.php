<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Plan\CoreUpgrade;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('requirements')]
    public function test_it_names_the_bundled_extensions_composer_json_holds_at_an_older_version(string $constraint, bool $held): void
    {
        $packages = [$this->ext('flarum/tags', 'v2.1.1', '^2.1.1')];

        $this->assertSame(
            $held ? [['package' => 'flarum/tags', 'constraint' => $constraint]] : [],
            (new CoreUpgrade())->heldBack($packages, ['flarum/tags' => $constraint], 'v2.1.2')
        );
    }

    /** @return iterable<string,array{string, bool}> */
    public static function requirements(): iterable
    {
        yield 'an exact version' => ['2.1.1', true];
        yield 'an exact version with a v' => ['v2.1.1', true];
        yield 'a range that ends before it' => ['>=2.1 <2.1.2', true];
        yield 'its release candidate' => ['2.1.2-RC1', true];
        yield 'any version' => ['*', false];
        yield 'a range that allows it' => ['^2.1.1', false];
        yield 'the same version' => ['2.1.2', false];
        yield 'a later release of that one extension' => ['2.1.2.1', false];
        yield 'the development branch' => ['2.x-dev', false];
        yield 'another branch' => ['dev-fix as 2.1.1', false];
        yield 'not a constraint' => ['nonsense!', false];
    }

    public function test_only_flarum_and_its_bundled_extensions_are_expected_to_move_with_it(): void
    {
        $core = ['name' => 'flarum/core', 'version' => 'v2.1.1', 'type' => 'library'];
        $library = ['name' => 'flarum/json-api-server', 'version' => '0.1.6', 'type' => 'library'];

        $this->assertSame([['package' => 'flarum/core', 'constraint' => '2.1.1']], (new CoreUpgrade())->heldBack(
            [$core, $library, $this->ext('acme/widget', '1.0.0', '^2.0')],
            ['flarum/core' => '2.1.1', 'flarum/json-api-server' => '0.1.6', 'acme/widget' => '1.0.0'],
            'v2.1.2'
        ));
    }
}
