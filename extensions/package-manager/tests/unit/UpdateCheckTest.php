<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Config\StabilityRule;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Testing\FakeHttp;
use Flarum\ExtensionManager\Work\PrivateIndex;
use Flarum\ExtensionManager\Work\UpdateCheck;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The rule: this produces a HINT, never a promise.
 *
 * "3.6.0 exists" and "you can have 3.6.0" are different questions, and only a
 * resolve answers the second. Conflating them makes update badges wrong, and a
 * badge people learn to distrust is
 * worse than no badge.
 */
final class UpdateCheckTest extends TestCase
{
    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir().'/mw-upd-'.bin2hex(random_bytes(6)).'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
        @unlink($this->cache.'.site/composer.json');
        @unlink($this->cache.'.site/composer.lock');
        @rmdir($this->cache.'.site');
    }

    private function check(): UpdateCheck
    {
        return new UpdateCheck($this->cache, new \GuzzleHttp\Client());
    }

    private function feed(array $map): callable
    {
        return fn (string $name) => $map[$name] ?? null;
    }

    public function test_it_finds_a_newer_stable_release(): void
    {
        $result = $this->check()->refresh(
            ['fof/pwa' => '2.0.0-beta.3'],
            $this->feed(['fof/pwa' => ['2.0.0-beta.3', '2.0.0-beta.4']])
        );

        $this->assertSame(['from' => '2.0.0-beta.3', 'to' => '2.0.0-beta.4'], $result['updates']['fof/pwa']);
    }

    public function test_an_up_to_date_package_is_not_reported(): void
    {
        $result = $this->check()->refresh(
            ['a/b' => '2.0.0'],
            $this->feed(['a/b' => ['1.0.0', '2.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_v_prefix_does_not_invent_an_update(): void
    {
        // "v2.0.0" and "2.0.0" are the same release. Reporting one as newer than
        // the other is the classic way a badge becomes permanent noise.
        $result = $this->check()->refresh(
            ['a/b' => '2.0.0'],
            $this->feed(['a/b' => ['v2.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_site_on_a_dev_branch_is_not_offered_a_tagged_release(): void
    {
        /*
         * And vice versa. Mixing them produces "update available: dev-main"
         * on a forum deliberately pinned to a stable tag, which trains people to
         * ignore the badge entirely.
         */
        $result = $this->check()->refresh(
            ['a/b' => 'dev-main'],
            $this->feed(['a/b' => ['dev-main', '1.0.0', '2.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_site_on_a_stable_tag_is_not_offered_a_dev_branch(): void
    {
        $result = $this->check()->refresh(
            ['a/b' => '1.0.0'],
            $this->feed(['a/b' => ['dev-main', '1.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_package_it_cannot_check_is_named_rather_than_assumed_current(): void
    {
        // Leaving a private package out would imply it is up to date, which is
        // a guess presented as a fact.
        $result = $this->check()->refresh(
            ['public/one' => '1.0.0', 'private/two' => '1.0.0'],
            $this->feed(['public/one' => ['1.0.0']])
        );

        $this->assertSame(['private/two'], $result['uncheckable']);
    }

    public function test_the_answer_is_cached_and_ages(): void
    {
        $check = new UpdateCheck($this->cache, new \GuzzleHttp\Client(), freshFor: 3600);

        $this->assertTrue($check->isStale(), 'never checked is stale');

        $check->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['2.0.0']]));

        $this->assertFalse($check->isStale());
        $this->assertSame(['from' => '1.0.0', 'to' => '2.0.0'], $check->cached()['updates']['a/b']);
    }

    public function test_only_extensions_and_flarum_itself_are_worth_checking(): void
    {
        /*
         * Run against a real forum this returned 59 "updates", nearly all
         * transitive — illuminate/collections 13.30.0 → 13.30.1, guzzle 7 → 8.
         * Nobody updates those individually; they arrive with the extension that
         * needs them, and several are pinned by flarum/core so the newer version
         * cannot be installed at all. A badge showing 59 when 4 things matter is
         * a badge people stop reading.
         */
        $interesting = $this->check()->interesting([
            ['name' => 'ernestdefoe/page-builder', 'version' => '3.5.0', 'type' => 'flarum-extension'],
            ['name' => 'flarum/core', 'version' => '2.0.0-rc.8', 'type' => 'library'],
            ['name' => 'illuminate/collections', 'version' => '13.30.0', 'type' => 'library'],
            ['name' => 'guzzlehttp/guzzle', 'version' => '7.15.5', 'type' => 'library'],
        ]);

        $this->assertSame(
            ['ernestdefoe/page-builder', 'flarum/core'],
            array_keys($interesting)
        );
    }

    public function test_a_library_the_forum_requires_itself_is_checked_and_its_dependencies_are_not(): void
    {
        /*
         * fof/redis is a Composer library, not an extension, so it went
         * unreported and its stable release unseen (Ernest, 2026-10-10). The
         * forum requires it in its own composer.json; predis/predis arrives
         * with it, and nobody chose that.
         */
        $interesting = $this->check()->interesting([
            ['name' => 'fof/redis', 'version' => 'v2.0.0-rc.3', 'type' => 'library'],
            ['name' => 'predis/predis', 'version' => 'v2.4.0', 'type' => 'library'],
            ['name' => 'ernestdefoe/page-builder', 'version' => '3.5.0', 'type' => 'flarum-extension'],
        ], ['fof/redis', 'ernestdefoe/page-builder']);

        $this->assertSame(['fof/redis', 'ernestdefoe/page-builder'], array_keys($interesting));
    }

    public function test_direct_requires_are_packages_not_platform_requirements(): void
    {
        $dir = sys_get_temp_dir().'/mw-req-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir.'/composer.json', json_encode(['require' => [
            'php' => '^8.3', 'ext-json' => '*', 'lib-pcre' => '*', 'flarum/core' => '^2.0', 'fof/redis' => '^2.0',
        ]]));

        try {
            $this->assertSame(['flarum/core', 'fof/redis'], UpdateCheck::directRequires($dir.'/composer.json'));
            $this->assertSame([], UpdateCheck::directRequires($dir.'/missing.json'));
        } finally {
            unlink($dir.'/composer.json');
            rmdir($dir);
        }
    }

    public function test_a_never_checked_cache_reads_as_empty_rather_than_erroring(): void
    {
        $cached = $this->check()->cached();

        $this->assertNull($cached['checkedAt']);
        $this->assertSame([], $cached['updates']);
    }

    /**
     * A branch install is not a failed check.
     *
     * `dev-main` has no version to be newer than, and whether the branch has
     * moved is something only a resolve can answer. Counting these as
     * "could not be checked" told an admin that four extensions were a problem
     * when they were reachable and fine — two wrong things in one sentence.
     */
    public function test_a_branch_install_is_reported_as_tracking_not_as_uncheckable(): void
    {
        $check = new UpdateCheck($this->cache, new \GuzzleHttp\Client());

        $result = $check->refresh(
            ['vendor/branchy' => 'dev-main', 'vendor/tagged' => '1.0.0'],
            fn (string $name): ?array => $name === 'vendor/tagged' ? ['1.0.0', '1.1.0'] : null
        );

        $this->assertSame(['vendor/branchy'], $result['tracking']);
        $this->assertSame([], $result['uncheckable']);
        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0'], $result['updates']['vendor/tagged']);
    }

    /** And it costs no request, which is what keeps a nightly check cheap. */
    public function test_a_branch_install_is_never_fetched(): void
    {
        $check = new UpdateCheck($this->cache, new \GuzzleHttp\Client());
        $asked = [];

        $check->refresh(
            ['vendor/branchy' => 'dev-main', 'vendor/other' => '1.x-dev'],
            function (string $name) use (&$asked): null {
                $asked[] = $name;

                return null;
            }
        );

        $this->assertSame([], $asked, 'Nothing to ask: neither has a version to compare.');
    }

    /** Something genuinely unreachable is still named, not quietly dropped. */
    public function test_an_unreachable_package_is_still_reported(): void
    {
        $check = new UpdateCheck($this->cache, new \GuzzleHttp\Client());

        $result = $check->refresh(['vendor/private' => '1.0.0'], fn (): null => null);

        $this->assertSame(['vendor/private'], $result['uncheckable']);
        $this->assertSame([], $result['tracking']);
    }

    /**
     * A fresh install has no storage/extension-manager yet — nothing makes it until
     * the first run. The check used to write into the missing directory, the @
     * hid it, and the screen said "Not checked yet" forever.
     */
    public function test_the_result_is_kept_when_its_directory_does_not_exist_yet(): void
    {
        $dir = sys_get_temp_dir().'/mw-fresh-'.bin2hex(random_bytes(6));
        $check = new UpdateCheck($dir.'/extension-manager/updates.json', new \GuzzleHttp\Client());

        $check->refresh(['a/b' => '1.0.0'], fn (): array => ['1.0.0', '1.1.0']);

        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0'], $check->cached()['updates']['a/b'] ?? null);
        $this->assertFalse($check->isStale());

        @unlink($dir.'/extension-manager/updates.json');
        @rmdir($dir.'/extension-manager');
        @rmdir($dir);
    }

    /**
     * ClaudiusH, 2026-10-07: straight after updating Mobile Tab to 2.0.1 its
     * card still offered "2.0.0 → 2.0.1", from the check saved before it.
     */
    public function test_an_update_already_installed_is_no_longer_offered(): void
    {
        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => [
            'acpl/mobile-tab' => ['from' => '2.0.0', 'to' => '2.0.1'],
            'flarum/extension-manager' => ['from' => 'v1.13.0', 'to' => 'v1.14.0'],
            'fof/upload' => ['from' => '2.0.0-beta.7', 'to' => '2.0.2'],
            'acme/gone' => ['from' => '1.0.0', 'to' => '1.1.0'],
        ]]));
        $lock = $this->cache.'.lock';
        file_put_contents($lock, json_encode(['packages' => [
            ['name' => 'acpl/mobile-tab', 'type' => 'flarum-extension', 'version' => '2.0.1'],
            ['name' => 'flarum/extension-manager', 'type' => 'flarum-extension', 'version' => 'v1.14.0'],
            ['name' => 'fof/upload', 'type' => 'flarum-extension', 'version' => '2.0.0'],
        ]]));

        $updates = $this->check()->current($lock)['updates'];
        @unlink($lock);

        /*
         * acme/gone is no longer installed, so it is not offered either. It
         * used to be kept, and `update --all` then refused the whole run
         * because one of the packages it was handed was not installed.
         */
        $this->assertSame(['fof/upload'], array_keys($updates));
        // Part of the way there: still offered, from where it really is now.
        $this->assertSame(['from' => '2.0.0', 'to' => '2.0.2'], $updates['fof/upload']);
    }

    public function test_p2_is_expanded_so_every_version_gets_its_release_link(): void
    {
        // As Packagist sends it: source on the first entry only, inherited after.
        [$versions, $notes] = UpdateCheck::readP2([
            ['version' => 'v1.2.0', 'source' => ['url' => 'https://github.com/acme/widget.git', 'type' => 'git']],
            ['version' => 'v1.1.0'],
            ['version' => 'dev-main'],
        ]);

        $this->assertSame(['v1.2.0', 'v1.1.0', 'dev-main'], $versions);
        $this->assertSame([
            'v1.2.0' => 'https://github.com/acme/widget/releases/tag/v1.2.0',
            'v1.1.0' => 'https://github.com/acme/widget/releases/tag/v1.1.0',
        ], $notes);
    }

    public function test_an_unset_source_stops_being_inherited(): void
    {
        [, $notes] = UpdateCheck::readP2([
            ['version' => '2.0.0', 'source' => ['url' => 'https://github.com/acme/widget.git']],
            ['version' => '1.0.0', 'source' => '__unset'],
        ]);

        $this->assertSame(['2.0.0'], array_keys($notes));
    }

    public function test_only_github_tags_get_a_release_link(): void
    {
        $this->assertSame('https://github.com/a/b/releases/tag/1.0.0', UpdateCheck::releaseUrl('git@github.com:a/b.git', '1.0.0'));
        $this->assertSame('https://github.com/a/b.c/releases/tag/1.0.0', UpdateCheck::releaseUrl('https://github.com/a/b.c', '1.0.0'));
        $this->assertNull(UpdateCheck::releaseUrl('https://gitlab.com/a/b.git', '1.0.0'));
        $this->assertNull(UpdateCheck::releaseUrl('https://github.com/a/b.git', 'dev-main'));
        $this->assertNull(UpdateCheck::releaseUrl('https://github.com.evil.example/a/b.git', '1.0.0'));
    }

    public function test_an_update_carries_its_release_link_and_keeps_it_after_a_partial_update(): void
    {
        $check = $this->check();
        $notes = new \ReflectionProperty(UpdateCheck::class, 'releaseNotes');
        $notes->setValue($check, ['a/b' => ['3.0.0' => 'https://github.com/a/b/releases/tag/3.0.0']]);

        $result = $check->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['1.0.0', '2.0.0', '3.0.0']]));

        $this->assertSame('https://github.com/a/b/releases/tag/3.0.0', $result['updates']['a/b']['notes']);

        $lock = $this->cache.'.lock';
        file_put_contents($lock, json_encode(['packages' => [['name' => 'a/b', 'version' => '2.0.0', 'type' => 'flarum-extension']]]));
        $current = $check->current($lock);
        @unlink($lock);

        $this->assertSame(['from' => '2.0.0', 'to' => '3.0.0', 'notes' => 'https://github.com/a/b/releases/tag/3.0.0'], $current['updates']['a/b']);
    }

    public function test_a_private_package_gets_its_release_link_from_the_second_source(): void
    {
        $result = $this->check()->refresh(
            ['acme/paid' => '1.0.0'],
            $this->feed(['acme/paid' => ['1.0.0', '1.1.0']]),
            fn (string $name): array => $name === 'acme/paid' ? ['1.1.0' => 'https://github.com/acme/paid/releases/tag/1.1.0'] : [],
        );

        $this->assertSame('https://github.com/acme/paid/releases/tag/1.1.0', $result['updates']['acme/paid']['notes']);
    }

    // ── what the forum allows (issue 5357, item 10) ─────────────────────────

    /**
     * A release candidate on a stable forum is a badge Update can never clear:
     * Composer answers "Nothing to modify in lock file", and the badge stays.
     */
    public function test_a_release_candidate_is_not_offered_to_a_stable_forum(): void
    {
        $result = $this->check()->refresh(
            ['a/b' => '1.0.0'],
            $this->feed(['a/b' => ['1.0.0', '1.1.0-RC1', '1.1.0-beta.2']]),
            rule: new StabilityRule()
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_stable_forum_is_still_offered_a_newer_stable_release_over_a_newer_candidate(): void
    {
        $result = $this->check()->refresh(
            ['a/b' => '1.0.0'],
            $this->feed(['a/b' => ['1.0.0', '1.1.0', '1.2.0-RC1']]),
            rule: new StabilityRule()
        );

        $this->assertSame('1.1.0', $result['updates']['a/b']['to']);
    }

    /** `2.0.0-b2` is a beta, though it never spells the word out. */
    public function test_a_short_beta_suffix_is_still_a_beta(): void
    {
        $result = $this->check()->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['1.0.0', '2.0.0-b2']]), rule: new StabilityRule());

        $this->assertSame([], $result['updates']);
    }

    public function test_a_forum_that_allows_betas_is_offered_one(): void
    {
        $rule = $this->rule(['minimum-stability' => 'beta']);

        $result = $this->check()->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['1.0.0', '1.1.0-beta.1']]), rule: $rule);

        $this->assertSame('1.1.0-beta.1', $result['updates']['a/b']['to']);
    }

    /**
     * prefer-stable does not forbid a beta, but Composer picks the most
     * stable release there is, so a newer beta never beats a stable one, and
     * a stable release beats a newer beta of the next version.
     */
    public function test_under_prefer_stable_only_the_most_stable_releases_compete(): void
    {
        $rule = $this->rule(['minimum-stability' => 'beta', 'prefer-stable' => true]);

        $result = $this->check()->refresh(
            ['a/b' => '1.0.0', 'c/d' => '2.0.0-beta.3'],
            $this->feed(['a/b' => ['1.0.0', '1.1.0', '1.2.0-beta.1'], 'c/d' => ['2.0.0-beta.3', '2.0.0-beta.4']]),
            rule: $rule
        );

        $this->assertSame('1.1.0', $result['updates']['a/b']['to']);
        // Nothing stable exists for c/d, so its newest beta is what Composer would pick.
        $this->assertSame('2.0.0-beta.4', $result['updates']['c/d']['to']);
    }

    /**
     * A requirement that names a beta (`^2.0.0-beta.3`) or carries a flag
     * (`^2.0@beta`) lets that package, and only that one, be a beta.
     */
    public function test_a_packages_own_requirement_can_allow_a_beta_of_it_alone(): void
    {
        $rule = $this->rule(['require' => ['fof/pwa' => '^2.0.0-beta.3', 'fof/upload' => '^2.0@beta', 'acme/other' => '^1.0']]);

        $result = $this->check()->refresh(
            ['fof/pwa' => '2.0.0-beta.3', 'fof/upload' => '2.0.0', 'acme/other' => '1.0.0'],
            $this->feed([
                'fof/pwa' => ['2.0.0-beta.3', '2.0.0-beta.4'],
                'fof/upload' => ['2.0.0', '2.1.0-beta.1'],
                'acme/other' => ['1.0.0', '1.1.0-beta.1'],
            ]),
            rule: $rule
        );

        $this->assertSame(['fof/pwa', 'fof/upload'], array_keys($result['updates']));
    }

    /** The whole check, as "Check now" runs it, reads the rule from composer.json. */
    public function test_the_site_check_reads_minimum_stability_from_composer_json(): void
    {
        $base = $this->site(['require' => ['flarum/core' => '^2.0', 'acme/thing' => '^1.0']], ['acme/thing' => '1.0.0']);

        $check = new UpdateCheck($this->cache, FakeHttp::client(fn (string $url): string|false|null => str_contains($url, 'acme/thing')
            ? json_encode(['packages' => ['acme/thing' => [['version' => '1.1.0-RC1'], ['version' => '1.0.0']]]])
            : null));

        $result = $check->refreshSite(EnglishTranslator::make(), $base);

        $this->assertSame([], $result['updates']);
    }

    public function test_a_release_the_installed_core_cannot_run_is_not_offered(): void
    {
        $http = $this->packagist(['acme/thing' => [
            ['version' => '1.1.0', 'require' => ['flarum/core' => '^2.2']],
            ['version' => '1.0.1', 'require' => ['flarum/core' => '^2.1']],
        ]]);

        $result = $this->checkSite($http, 'v2.1.0', ['acme/thing' => '1.0.0']);
        $this->assertSame('1.0.1', $result['updates']['acme/thing']['to']);
        $this->assertSame('^2.1', $result['updates']['acme/thing']['core']);

        @unlink($this->cache);
        $result = $this->checkSite($http, 'v2.2.0', ['acme/thing' => '1.0.0']);
        $this->assertSame('1.1.0', $result['updates']['acme/thing']['to']);
    }

    /** Packagist's minified p2 unsets an inherited key with `__unset`. */
    public function test_a_release_with_no_core_requirement_is_offered(): void
    {
        $http = $this->packagist(['acme/thing' => [
            ['version' => '1.2.0', 'require' => ['flarum/core' => '^9.0']],
            ['version' => '1.1.0', 'require' => '__unset'],
        ]]);

        $result = $this->checkSite($http, 'v2.1.0', ['acme/thing' => '1.0.0']);

        $this->assertSame('1.1.0', $result['updates']['acme/thing']['to']);
        $this->assertArrayNotHasKey('core', $result['updates']['acme/thing']);
    }

    /** Composer will not install a release whose requirement it cannot parse. */
    public function test_a_release_whose_core_requirement_cannot_be_read_is_not_offered(): void
    {
        $http = $this->packagist(['acme/thing' => [
            ['version' => '1.1.0', 'require' => ['flarum/core' => 'not a constraint']],
            ['version' => '1.0.1', 'require' => ['flarum/core' => '^2.1']],
        ]]);

        $result = $this->checkSite($http, 'v2.1.0', ['acme/thing' => '1.0.0']);

        $this->assertSame('1.0.1', $result['updates']['acme/thing']['to']);
    }

    public function test_a_forum_on_a_core_branch_is_held_to_its_number_if_it_has_one(): void
    {
        $http = $this->packagist(['acme/thing' => [
            ['version' => '2.0.0', 'require' => ['flarum/core' => '^3.0']],
            ['version' => '1.1.0', 'require' => ['flarum/core' => '^2.2']],
        ]]);

        $result = $this->checkSite($http, '2.x-dev', ['acme/thing' => '1.0.0']);
        $this->assertSame('1.1.0', $result['updates']['acme/thing']['to']);

        @unlink($this->cache);
        $result = $this->checkSite($http, 'dev-main', ['acme/thing' => '1.0.0']);
        $this->assertSame('2.0.0', $result['updates']['acme/thing']['to']);
    }

    /** Packagist did not answer this time, and core has been rolled back since the last check. */
    public function test_a_carried_over_release_the_installed_core_cannot_run_is_dropped(): void
    {
        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => [
            'acme/new' => ['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.2'],
            'acme/fits' => ['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.1'],
        ]]));

        $result = $this->check()->refresh(['flarum/core' => 'v2.1.0', 'acme/new' => '1.0.0', 'acme/fits' => '1.0.0'], fn (): bool => false);

        $this->assertSame(['acme/fits'], array_keys($result['updates']));
    }

    public function test_a_protected_composer_repository_requirement_is_respected(): void
    {
        $protected = new class extends PrivateIndex {
            public function __construct()
            {
            }

            public function versionsFor(string $package): ?array
            {
                return ['1.0.0', '1.0.1', '1.1.0'];
            }

            public function releaseNotesFor(string $package): array
            {
                return [];
            }

            public function coreRequirementsFor(string $package): array
            {
                return ['1.1.0' => '^2.2', '1.0.1' => '^2.1'];
            }
        };

        $check = new UpdateCheck($this->cache, FakeHttp::client(fn (): null => null));
        $result = $check->refreshWith(['flarum/core' => 'v2.1.0', 'acme/paid' => '1.0.0'], $protected);

        $this->assertSame(['from' => '1.0.0', 'to' => '1.0.1', 'core' => '^2.1'], $result['updates']['acme/paid']);
    }

    /**
     * A check saved before core was rolled back, or saved under another core,
     * stops offering what the installed core cannot run. An entry saved
     * before requirements were recorded is kept.
     */
    public function test_a_saved_release_the_installed_core_cannot_run_is_no_longer_offered(): void
    {
        $base = $this->site(['require' => ['flarum/core' => '^2.1']], ['flarum/core' => 'v2.1.0', 'acme/new' => '1.0.0', 'acme/fits' => '1.0.0', 'acme/old' => '1.0.0']);
        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => [
            'acme/new' => ['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.2'],
            'acme/fits' => ['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.1'],
            'acme/old' => ['from' => '1.0.0', 'to' => '1.1.0'],
        ]]));

        $updates = $this->check()->current($base.'/composer.lock')['updates'];

        $this->assertSame(['acme/fits', 'acme/old'], array_keys($updates));
    }

    public function test_p2_carries_each_versions_core_requirement(): void
    {
        [, , $core] = UpdateCheck::readP2([
            ['version' => '1.2.0', 'require' => ['flarum/core' => '^2.2', 'php' => '^8.3']],
            ['version' => '1.1.0'],
            ['version' => '1.0.0', 'require' => ['php' => '^8.2']],
            ['version' => '0.9.0', 'require' => '__unset'],
            ['version' => '0.8.0', 'require' => ['flarum/core' => 'self.version']],
        ]);

        $this->assertSame(['1.2.0' => '^2.2', '1.1.0' => '^2.2', '0.8.0' => '0.8.0'], $core);
    }

    public function test_p2_carries_what_each_version_conflicts_with(): void
    {
        [, , , $conflicts] = UpdateCheck::readP2([
            ['version' => 'v2.1.2', 'conflict' => ['flarum/tags' => '<2.1.2', 'fof/pwa' => '<2.1.0']],
            ['version' => 'v2.1.1', 'conflict' => ['flarum/tags' => '<2.1.0-beta.5']],
            ['version' => 'v2.1.0'],
            ['version' => 'v2.0.2', 'conflict' => '__unset'],
        ]);

        $this->assertSame(['flarum/tags' => '<2.1.2', 'fof/pwa' => '<2.1.0'], $conflicts['v2.1.2']);
        $this->assertSame(['flarum/tags' => '<2.1.0-beta.5'], $conflicts['v2.1.0']);
        $this->assertArrayNotHasKey('v2.0.2', $conflicts);
    }

    /** Flarum 2.1.2 refused flarum/tags 2.1.1, whose own update needed Flarum 2.1.2. */
    public function test_the_check_keeps_what_has_to_move_with_a_newer_core(): void
    {
        $http = $this->packagist(['flarum/core' => [
            ['version' => 'v2.1.2', 'conflict' => ['flarum/tags' => '<2.1.2', 'fof/pwa' => '<2.1.0', 'acme/absent' => '*']],
            ['version' => 'v2.1.1', 'conflict' => '__unset'],
        ], 'flarum/tags' => [
            ['version' => 'v2.1.2', 'require' => ['flarum/core' => '^2.1.2']],
            ['version' => 'v2.1.1', 'require' => ['flarum/core' => '^2.1.1']],
        ], 'fof/pwa' => [['version' => '2.1.5', 'require' => ['flarum/core' => '^2.1']]]]);
        $installed = ['flarum/core' => 'v2.1.1', 'flarum/tags' => 'v2.1.1', 'fof/pwa' => '2.1.5'];
        $base = $this->site(['require' => array_fill_keys(array_keys($installed), '^2.0')], $installed);

        $check = new UpdateCheck($this->cache, $http);
        $found = $check->refresh($installed)['updates'];

        $this->assertArrayNotHasKey('flarum/tags', $found, 'not offered by itself: it needs the newer core');
        $this->assertSame(['flarum/core', 'flarum/tags'], $check->withRefused(['flarum/core', 'flarum/tags'], $base.'/composer.lock'));
        $this->assertSame(['fof/pwa', 'flarum/core', 'flarum/tags'], $check->withRefused(['fof/pwa', 'flarum/core'], $base.'/composer.lock'));
        $this->assertSame(['fof/pwa'], $check->withRefused(['fof/pwa'], $base.'/composer.lock'), 'only together with Flarum');

        // Moved: nothing is left to take along.
        $after = $this->site(['require' => ['flarum/core' => '^2.0']], ['flarum/core' => 'v2.1.2', 'flarum/tags' => 'v2.1.2']);
        $this->assertSame(['flarum/core'], $check->withRefused(['flarum/core'], $after.'/composer.lock'));
    }

    /** Flarum's own answer can come before or after the others'. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_check_works_out_which_release_goes_with_a_newer_core(bool $coreFirst): void
    {
        $extensions = ['flarum/tags' => 'v2.1.1', 'acme/refused' => '2.1.1', 'acme/later' => '1.0.0', 'acme/beta' => '1.0.0', 'acme/away' => '1.0.0', 'acme/fine' => '1.0.0'];
        $core = ['flarum/core' => 'v2.1.1'];

        $http = $this->packagist($this->refusingCore(['flarum/tags' => '<2.1.2', 'acme/refused' => '<2.1.3', 'acme/later' => '<1.1', 'acme/beta' => '<1.1', 'acme/away' => '<1.1', 'acme/fine' => '<1.0']) + [
            'flarum/tags' => [
                ['version' => 'v2.1.2', 'require' => ['flarum/core' => '^2.1.2']],
                ['version' => 'v2.1.1', 'require' => ['flarum/core' => '^2.1.1']],
            ],
            // A release newer than the installed one, which the newer Flarum refuses too.
            'acme/refused' => [['version' => '2.1.2', 'require' => ['flarum/core' => '^2.1']], ['version' => '2.1.1']],
            // The newest needs a Flarum after that one.
            'acme/later' => [['version' => '1.2.0', 'require' => ['flarum/core' => '^2.2']], ['version' => '1.1.0', 'require' => ['flarum/core' => '^2.1']], ['version' => '1.0.0']],
            // The only one that fits isn't stable, and the forum is.
            'acme/beta' => [['version' => '1.1.0-beta.1', 'require' => ['flarum/core' => '^2.1']], ['version' => '1.0.0']],
            'acme/fine' => [['version' => '1.0.0', 'require' => ['flarum/core' => '^2.1']]],
        ]);

        $base = $this->site(['require' => $core + $extensions], $coreFirst ? $core + $extensions : $extensions + $core);
        $along = ((array) (new UpdateCheck($this->cache, $http))->refreshSite(EnglishTranslator::make(), $base))['updates']['flarum/core']['along'];

        ksort($along);
        $this->assertSame(['acme/beta' => null, 'acme/later' => '1.1.0', 'acme/refused' => null, 'flarum/tags' => 'v2.1.2'], $along);
    }

    /** A release that was found stays published; that there was none can have changed. */
    public function test_a_package_that_cannot_be_asked_keeps_the_release_that_goes_with_the_same_core(): void
    {
        $installed = ['flarum/core' => 'v2.1.1', 'flarum/tags' => 'v2.1.1', 'acme/none' => '1.0.0'];
        $core = $this->refusingCore(['flarum/tags' => '<2.1.2', 'acme/none' => '<1.1']);
        $along = fn (array $packages): array => (new UpdateCheck($this->cache, $this->packagist($packages)))->refresh($installed)['updates']['flarum/core']['along'];

        $this->assertSame(['flarum/tags' => 'v2.1.2', 'acme/none' => null], $along($core + ['flarum/tags' => [['version' => 'v2.1.2']], 'acme/none' => [['version' => '1.0.0']]]));
        $this->assertSame(['flarum/tags' => 'v2.1.2'], $along($core));

        $core['flarum/core'][0]['version'] = 'v2.1.3';
        $this->assertSame([], $along($core));
    }

    /** Where a forum can go while something keeps it from the newest. */
    #[TestWith(['^2.1', '2.1.0', 'v2.1.2'])]
    #[TestWith(['~2.1.0 <2.1.2', '2.1.0', 'v2.1.1'])]
    #[TestWith(['v2.1.0', '2.1.0', null])]
    #[TestWith(['^2.1', '2.0.0', 'v2.1.1'])]
    public function test_the_check_keeps_the_newest_older_core_that_refuses_nothing_installed(string $requirement, string $tags, ?string $older): void
    {
        $http = $this->packagist(['flarum/core' => [
            ['version' => 'v2.2.0', 'conflict' => ['flarum/tags' => '<2.2']],
            ['version' => 'v2.2.0-beta.1'],
            ['version' => 'v2.1.2', 'conflict' => ['flarum/tags' => '<2.1']],
            ['version' => 'v2.1.1', 'conflict' => '__unset'],
            ['version' => 'v2.1.0'],
        ]]);
        $base = $this->site(['require' => ['flarum/core' => $requirement]], ['flarum/core' => 'v2.1.0', 'flarum/tags' => $tags]);
        $check = new UpdateCheck($this->cache, $http);
        $check->refreshSite(EnglishTranslator::make(), $base);

        $core = $check->current($base.'/composer.lock')['updates']['flarum/core'];
        $this->assertSame(['v2.2.0', $older], [$core['to'], $core['older']]);

        // Reached since the check.
        $this->site(['require' => ['flarum/core' => '^2.1']], ['flarum/core' => 'v2.1.2', 'flarum/tags' => $tags]);
        $this->assertNull($check->current($base.'/composer.lock')['updates']['flarum/core']['older']);
    }

    /** Without `conflict`, nobody looked: a version of the Extension Manager that didn't keep it saved the check. */
    public function test_a_core_that_refuses_nothing_is_not_one_nobody_looked_at(): void
    {
        $check = new UpdateCheck($this->cache, $this->packagist(['flarum/core' => [['version' => 'v2.1.2'], ['version' => 'v2.1.1']]]));

        $this->assertSame([], $check->refresh(['flarum/core' => 'v2.1.1'])['updates']['flarum/core']['conflict']);
        $this->assertFalse($check->isStale());

        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => ['flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2']]]));
        $this->assertTrue($check->isStale());
    }

    public function test_what_goes_with_a_newer_core_is_held_against_what_is_installed_now(): void
    {
        $save = function (array $core): UpdateCheck {
            file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => ['flarum/core' => ['from' => 'v2.1.1', 'to' => 'v2.1.2'] + $core]]));

            return new UpdateCheck($this->cache, new \GuzzleHttp\Client());
        };
        $lock = $this->site(['minimum-stability' => 'stable'], ['flarum/core' => 'v2.1.1', 'flarum/tags' => 'v2.1.1', 'acme/moved' => '1.1.0', 'acme/beta' => '1.0.0']).'/composer.lock';
        $conflict = ['flarum/tags' => '<2.1.2', 'acme/moved' => '<1.1', 'acme/beta' => '<1.1', 'acme/gone' => '<1.1'];

        $core = $save(['conflict' => $conflict, 'along' => ['flarum/tags' => 'v2.1.2', 'acme/moved' => '1.1.0', 'acme/beta' => '1.1.0-beta.1', 'acme/gone' => null]])->current($lock)['updates']['flarum/core'];

        $this->assertSame(['flarum/tags' => '<2.1.2', 'acme/beta' => '<1.1'], $core['conflict']);
        $this->assertSame(['flarum/tags' => 'v2.1.2'], $core['along'], 'not a beta on a stable forum');

        // Saved by a version that did not work it out.
        $this->assertSame([], $save(['conflict' => $conflict])->current($lock)['updates']['flarum/core']['along']);
        $this->assertSame(['from' => 'v2.1.1', 'to' => 'v2.1.2'], $save([])->current($lock)['updates']['flarum/core']);
        $this->assertSame(['flarum/core'], $save([])->withRefused(['flarum/core'], $lock));
    }

    /** Composer picks among what composer.json admits, so an older release that fits is what the package moves to. */
    public function test_the_release_that_goes_with_a_newer_core_is_one_composer_json_admits(): void
    {
        $extensions = ['acme/older' => '2.0.4', 'acme/dev' => '2.0.4', 'acme/left-out' => '2.0.4', 'acme/unreadable' => '2.0.4'];
        $releases = array_map(fn (string $version): array => ['version' => $version, 'require' => ['flarum/core' => '^2.0']], ['2.2.0', '2.1.5', '2.0.4']);
        $http = $this->packagist($this->refusingCore(array_fill_keys(array_keys($extensions), '<2.1.0')) + array_fill_keys(array_keys($extensions), $releases));

        $base = $this->site([
            'require' => ['flarum/core' => '^2.1', 'Acme/Older' => '~2.0.0 || ~2.1.0', 'acme/left-out' => '~2.0.1', 'acme/unreadable' => 'self.version'],
            'require-dev' => ['acme/dev' => '<2.2'],
        ], ['flarum/core' => 'v2.1.1'] + $extensions);

        $this->assertSame(
            ['acme/older' => '2.1.5', 'acme/dev' => '2.1.5', 'acme/left-out' => '2.2.0', 'acme/unreadable' => '2.2.0'],
            ((array) (new UpdateCheck($this->cache, $http))->refreshSite(EnglishTranslator::make(), $base))['updates']['flarum/core']['along']
        );
    }

    /** A check saved before the rule, or before minimum-stability was raised, stops offering it. */
    public function test_a_saved_release_candidate_is_no_longer_offered_to_a_stable_forum(): void
    {
        $base = $this->site(['require' => ['acme/thing' => '^1.0', 'acme/beta' => '^1.0@beta']], ['acme/thing' => '1.0.0', 'acme/beta' => '1.0.0']);
        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => [
            'acme/thing' => ['from' => '1.0.0', 'to' => '1.1.0-RC1'],
            'acme/beta' => ['from' => '1.0.0', 'to' => '1.1.0-beta.1'],
        ]]));

        $updates = $this->check()->current($base.'/composer.lock')['updates'];

        $this->assertSame(['acme/beta'], array_keys($updates));
    }

    // ── when Packagist does not answer (issue 5357, item 11) ────────────────

    /**
     * An outage used to save `updates: []` with a fresh time, so every badge
     * vanished until the next check, hours later.
     */
    public function test_a_package_that_could_not_be_asked_keeps_what_the_last_check_found(): void
    {
        $check = $this->check();
        $check->refresh(['a/b' => '1.0.0', 'c/d' => '1.0.0'], $this->feed(['a/b' => ['1.1.0'], 'c/d' => ['1.2.0']]));

        $result = $check->refresh(['a/b' => '1.0.0', 'c/d' => '1.0.0'], fn (string $name): bool|array => $name === 'a/b' ? false : ['1.0.0']);

        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0'], $result['updates']['a/b'] ?? null);
        $this->assertArrayNotHasKey('c/d', $result['updates'], 'answered: up to date now, so dropped');
        $this->assertSame(['a/b'], $result['unreachable']);
        $this->assertSame([], $result['uncheckable'], 'not "no repository lists it": it could not be asked');
        $this->assertSame($result['updates'], $check->cached()['updates']);
    }

    /** A package Packagist does not know (a 404) is still answered: nothing to offer. */
    public function test_a_package_no_source_knows_drops_what_the_last_check_found(): void
    {
        $check = $this->check();
        $check->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['1.1.0']]));

        $result = $check->refresh(['a/b' => '1.0.0'], fn (): null => null);

        $this->assertSame([], $result['updates']);
        $this->assertSame(['a/b'], $result['uncheckable']);
    }

    /** What the last check found for a package since removed is not carried over. */
    public function test_a_package_no_longer_installed_is_not_carried_over(): void
    {
        $check = $this->check();
        $check->refresh(['a/b' => '1.0.0', 'gone/pkg' => '1.0.0'], $this->feed(['a/b' => ['1.1.0'], 'gone/pkg' => ['2.0.0']]));

        $result = $check->refresh(['a/b' => '1.0.0'], fn (): bool => false);

        $this->assertSame(['a/b'], array_keys($result['updates']));
    }

    /** A package now on a branch has no version to compare, so its old entry goes. */
    public function test_a_package_moved_to_a_branch_drops_what_the_last_check_found(): void
    {
        $check = $this->check();
        $check->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['1.1.0']]));

        $result = $check->refresh(['a/b' => 'dev-main'], fn (): bool => false);

        $this->assertSame([], $result['updates']);
        $this->assertSame(['a/b'], $result['tracking']);
    }

    /**
     * Packagist down does not stop a protected repository from answering for
     * its own package, and a package neither knows is "could not ask" while
     * Packagist could not be asked.
     */
    public function test_a_protected_repository_still_answers_while_packagist_is_down(): void
    {
        $protected = new class extends PrivateIndex {
            public function __construct()
            {
            }

            public function versionsFor(string $package): ?array
            {
                return $package === 'acme/paid' ? ['1.0.0', '1.1.0'] : null;
            }

            public function releaseNotesFor(string $package): array
            {
                return [];
            }
        };

        $check = new UpdateCheck($this->cache, FakeHttp::client(fn (): null => null));
        $result = $check->refreshWith(['acme/paid' => '1.0.0', 'acme/public' => '1.0.0'], $protected);

        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0'], $result['updates']['acme/paid']);
        $this->assertSame(['acme/public'], $result['unreachable']);
    }

    /**
     * "Check now" is a web request. Out of time, it stops asking, and what it
     * did not ask keeps the last check's answer.
     */
    public function test_a_check_out_of_time_stops_asking_and_keeps_the_rest(): void
    {
        $check = $this->check();
        $check->refresh(['a/b' => '1.0.0', 'c/d' => '1.0.0'], $this->feed(['a/b' => ['1.1.0'], 'c/d' => ['1.2.0']]));
        $asked = [];

        $result = $check->refresh(['a/b' => '1.0.0', 'c/d' => '1.0.0'], function (string $name) use (&$asked): array {
            $asked[] = $name;

            return ['1.0.0'];
        }, budget: 0);

        $this->assertSame([], $asked);
        $this->assertSame(['a/b', 'c/d'], $result['unreachable']);
        $this->assertSame(['a/b', 'c/d'], array_keys($result['updates']));
    }

    /**
     * And it is saved as it goes, so a PHP or gateway timeout part of the way
     * through keeps every answer so far rather than losing them all.
     */
    public function test_each_answer_is_saved_before_the_next_package_is_asked(): void
    {
        $check = $this->check();
        $seen = null;

        $check->refresh(['a/b' => '1.0.0', 'c/d' => '1.0.0'], function (string $name) use (&$seen): array {
            if ($name === 'c/d') {
                $seen = UpdateCheck::cachedIn($this->cache)['updates'] ?? null;
            }

            return ['1.0.0', '1.1.0'];
        });

        $this->assertSame(['a/b' => ['from' => '1.0.0', 'to' => '1.1.0']], $seen);
    }

    /** The per-request timeout never outlasts the budget either. */
    public function test_a_slow_packagist_is_given_no_longer_than_the_budget_has_left(): void
    {
        $timeouts = [];
        $http = new \GuzzleHttp\Client(['handler' => function ($request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];

            return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200, [], '{"packages":{"a/b":[{"version":"1.0.0"}]}}'));
        }]);

        (new UpdateCheck($this->cache, $http))->refresh(['a/b' => '1.0.0'], budget: 5);
        (new UpdateCheck($this->cache, $http))->refresh(['a/b' => '1.0.0']);

        $this->assertLessThanOrEqual(5, $timeouts[0]);
        $this->assertSame(15, $timeouts[1]);
    }

    /** @param array<string,mixed> $composerJson */
    private function rule(array $composerJson): StabilityRule
    {
        $base = $this->site($composerJson, []);

        return StabilityRule::fromComposerJson($base.'/composer.json');
    }

    /**
     * Packagist's answer for a Flarum 2.1.2 that refuses these.
     *
     * @param array<string,string> $conflict
     * @return array<string,list<array<string,mixed>>>
     */
    private function refusingCore(array $conflict): array
    {
        return ['flarum/core' => [['version' => 'v2.1.2', 'conflict' => $conflict], ['version' => 'v2.1.1', 'conflict' => '__unset']]];
    }

    /** @param array<string,list<array<string,mixed>>> $packages minified p2 entries per package */
    private function packagist(array $packages): \GuzzleHttp\ClientInterface
    {
        return FakeHttp::client(function (string $url) use ($packages): ?string {
            foreach ($packages as $name => $entries) {
                if (str_contains($url, '/p2/'.$name.'.json')) {
                    return (string) json_encode(['packages' => [$name => $entries]]);
                }
            }

            return null;
        });
    }

    /**
     * @param array<string,string> $extensions
     * @return array<string,mixed>
     */
    private function checkSite(\GuzzleHttp\ClientInterface $http, string $core, array $extensions): array
    {
        $base = $this->site(['require' => ['flarum/core' => '^2.1'] + array_fill_keys(array_keys($extensions), '^1.0')], ['flarum/core' => $core] + $extensions);

        return (array) (new UpdateCheck($this->cache, $http))->refreshSite(EnglishTranslator::make(), $base);
    }

    /**
     * A forum directory: composer.json as given, composer.lock with these
     * extensions installed. Removed in tearDown.
     *
     * @param array<string,mixed> $composerJson
     * @param array<string,string> $installed
     */
    private function site(array $composerJson, array $installed): string
    {
        $base = $this->cache.'.site';
        @mkdir($base);
        file_put_contents($base.'/composer.json', json_encode($composerJson));
        file_put_contents($base.'/composer.lock', json_encode(['packages' => array_map(
            fn (string $name, string $version): array => ['name' => $name, 'version' => $version, 'type' => 'flarum-extension'],
            array_keys($installed),
            array_values($installed)
        )]));

        return $base;
    }
}
