<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Config\AuthTokens;
use Flarum\ExtensionManager\Config\JsonFile;
use Flarum\ExtensionManager\Config\Repositories;
use Flarum\ExtensionManager\Config\Stability;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Tests\Unreached;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The rules these protect:
 *
 *   - a stored credential is never readable back out of this extension;
 *   - a malformed composer.json is never written, and never overwritten;
 *   - the settings that decide whether Composer can find anything at all.
 */
final class ConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-config-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function file(string $name, ?array $data = null): JsonFile
    {
        $path = $this->dir.'/'.$name;

        if ($data !== null) {
            file_put_contents($path, json_encode($data));
        }

        return new JsonFile(EnglishTranslator::make(), $path);
    }

    // ── credentials ─────────────────────────────────────────────────────────

    public function test_a_stored_credential_is_never_returned(): void
    {
        /*
         * The single most important test here. A settings screen that shows
         * your GitHub token back to you turns every screenshot and support
         * ticket into a credential leak, and the person it leaks from has no
         * reason to think anything happened.
         */
        $auth = new AuthTokens(EnglishTranslator::make(), $this->file('auth.json', []));
        $auth->set('github-oauth', 'github.com', 'ghp_thismustneverappear');
        $auth->set('http-basic', 'floxum.com', 'sekrit', 'ernest');

        $reported = json_encode($auth->all());

        $this->assertStringNotContainsString('ghp_thismustneverappear', $reported);
        $this->assertStringNotContainsString('sekrit', $reported);

        // It does say WHICH hosts have one, which is the useful half.
        $this->assertStringContainsString('github.com', $reported);
        $this->assertStringContainsString('floxum.com', $reported);
        // And a username is not a secret — it is how two accounts are told apart.
        $this->assertStringContainsString('ernest', $reported);
    }

    public function test_the_credential_really_is_written_for_composer(): void
    {
        // Write-only to the admin, but Composer still has to be able to read it.
        $auth = new AuthTokens(EnglishTranslator::make(), $this->file('auth.json', []));
        $auth->set('github-oauth', 'github.com', 'ghp_token');

        $onDisk = json_decode(file_get_contents($this->dir.'/auth.json'), true);

        $this->assertSame('ghp_token', $onDisk['github-oauth']['github.com']);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/auth.json')), -4));
    }

    public function test_http_basic_needs_a_username(): void
    {
        $this->expectExceptionMessageMatches('/username/');
        (new AuthTokens(EnglishTranslator::make(), $this->file('auth.json', [])))->set('http-basic', 'floxum.com', 'pw');
    }

    public function test_a_url_pasted_where_a_hostname_belongs_is_refused(): void
    {
        // Composer matches on hostname; a URL here silently never matches.
        $this->expectExceptionMessageMatches('/hostname/');
        (new AuthTokens(EnglishTranslator::make(), $this->file('auth.json', [])))->set('github-oauth', 'https://github.com/', 'x');
    }

    /** Composer keys credentials by host and port, and a private registry is often on neither a public name nor port 443. */
    #[DataProvider('hosts')]
    public function test_a_host_composer_can_match_is_accepted(string $host): void
    {
        (new AuthTokens(EnglishTranslator::make(), $this->file('auth.json', [])))->set('bearer', $host, 'tok');

        $auth = json_decode((string) file_get_contents($this->dir.'/auth.json'), true);
        $this->assertSame('Bearer tok', AuthTokens::authorization($auth, 'https://'.$host.'/packages.json'));
    }

    public static function hosts(): array
    {
        return array_map(fn (string $h): array => [$h], [
            'floxum.com', 'registry.example.com:8443', 'localhost', 'localhost:8080', 'gitlab', '10.0.0.5', '10.0.0.5:3000', '[::1]:8443', 'xn--bcher-kva.example',
        ]);
    }

    #[DataProvider('notHosts')]
    public function test_what_composer_could_never_match_is_refused(string $host): void
    {
        $this->expectExceptionMessageMatches('/hostname/');
        (new AuthTokens(EnglishTranslator::make(), $this->file('auth.json', [])))->set('bearer', $host, 'tok');
    }

    public static function notHosts(): array
    {
        return array_map(fn (string $h): array => [$h], [
            '', 'https://floxum.com', 'floxum.com/composer', 'floxum.com:', 'floxum.com:https', 'floxum.com:99999', 'floxum.com:08443', 'floxum.com:0', '8080', 'user@floxum.com', 'two words', 'a..com', '-floxum.com', '::1', "floxum.com\nx",
        ]);
    }

    public function test_removing_a_credential_removes_the_empty_kind_too(): void
    {
        $auth = new AuthTokens(EnglishTranslator::make(), $this->file('auth.json', []));
        $auth->set('bearer', 'floxum.com', 'tok');
        $auth->remove('bearer', 'floxum.com');

        $this->assertSame([], json_decode(file_get_contents($this->dir.'/auth.json'), true));
    }

    // ── repositories ────────────────────────────────────────────────────────

    public function test_repositories_are_listed_with_their_type(): void
    {
        $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['repositories' => [
            ['type' => 'vcs', 'url' => 'https://github.com/a/b'],
            ['type' => 'composer', 'url' => 'https://floxum.com/composer'],
        ]]));

        $this->assertSame(['vcs', 'composer'], array_column($repos->all(), 'type'));
    }

    public function test_a_duplicate_repository_is_refused(): void
    {
        $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['repositories' => [
            ['type' => 'vcs', 'url' => 'https://github.com/a/b'],
        ]]));

        $this->expectExceptionMessageMatches('/already configured/');
        $repos->add('vcs', 'https://github.com/a/b/');
    }

    public function test_a_new_repository_goes_last(): void
    {
        // Composer resolves in order, so appending cannot change how anything
        // already installed is found.
        $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['repositories' => [
            ['type' => 'composer', 'url' => 'https://floxum.com/composer'],
        ]]));

        $repos->add('vcs', 'https://github.com/new/thing');

        $this->assertSame('https://floxum.com/composer', $repos->all()[0]['url']);
        $this->assertSame('https://github.com/new/thing', $repos->all()[1]['url']);
    }

    public function test_nonsense_is_not_written_into_composer_json(): void
    {
        $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', []));

        try {
            $repos->add('vcs', 'not a url');

            throw new Unreached('should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('repository URL', $e->getMessage());
        }

        $this->expectExceptionMessageMatches('/vcs, composer or path/');
        $repos->add('magic', 'https://example.test/x');
    }

    /** Composer refuses plain http:// and git:// while secure-http is on, so the form does too. */
    public function test_an_insecure_repository_is_refused_while_secure_http_is_on(): void
    {
        foreach (['http://repo.example.test', 'HTTP://repo.example.test', 'git://example.test/a/b.git'] as $url) {
            $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', []));

            try {
                $repos->add('composer', $url);

                throw new Unreached("$url should have been refused");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('secure-http', $e->getMessage());
            }

            $this->assertSame([], $repos->all(), 'nothing written');
        }
    }

    public function test_an_insecure_repository_is_accepted_where_composer_would_accept_it(): void
    {
        foreach ([['secure-http' => false], ['secure-http' => 'false'], ['disable-tls' => true]] as $config) {
            $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['config' => $config]));

            $this->assertFalse($repos->secureHttp());
            $repos->add('composer', 'http://repo.example.test');
            $this->assertSame('http://repo.example.test', $repos->all()[0]['url']);
        }

        $this->assertTrue((new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['config' => ['secure-http' => true]])))->secureHttp());
        $this->assertTrue((new Repositories(EnglishTranslator::make(), $this->file('composer.json', [])))->secureHttp());
    }

    public function test_removing_a_repository_that_is_not_there_says_so(): void
    {
        $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['repositories' => []]));

        $this->expectExceptionMessageMatches('/not in composer.json/');
        $repos->remove('https://github.com/a/b');
    }

    // ── stability ───────────────────────────────────────────────────────────

    public function test_stability_reports_and_sets(): void
    {
        $s = new Stability(EnglishTranslator::make(), $this->file('composer.json', ['minimum-stability' => 'beta', 'prefer-stable' => true]));

        $this->assertSame('beta', $s->current()['minimumStability']);
        $this->assertTrue($s->current()['preferStable']);

        $s->set('RC', false);
        $this->assertSame('RC', $s->current()['minimumStability']);
        $this->assertFalse($s->current()['preferStable']);
    }

    public function test_an_invented_stability_level_is_refused(): void
    {
        $this->expectExceptionMessageMatches('/must be one of/');
        (new Stability(EnglishTranslator::make(), $this->file('composer.json', [])))->set('mostly-fine', true);
    }

    public function test_every_level_explains_what_it_means(): void
    {
        // The consequence is what somebody is deciding about, not the word.
        $means = \Symfony\Component\Yaml\Yaml::parseFile(__DIR__.'/../../locale/en.yml')['flarum-extension-manager']['admin']['composer']['minimum_stability']['means'];

        foreach (Stability::LEVELS as $level) {
            $this->assertNotEmpty($means[strtolower($level)] ?? null, "$level has no explanation");
        }

        // Flarum 2 is stable now; the old copy said it was still a release candidate.
        $this->assertStringContainsString('Flarum 2 itself is stable', $means['stable']);
    }

    // ── the file itself ─────────────────────────────────────────────────────

    public function test_a_broken_composer_json_is_refused_rather_than_replaced(): void
    {
        /*
         * Treating unreadable JSON as an empty array would replace a file
         * somebody could still fix by hand with one built from nothing.
         */
        file_put_contents($this->dir.'/composer.json', '{"require": {,,,}');

        $this->expectExceptionMessageMatches('/not valid JSON/');
        (new Repositories(EnglishTranslator::make(), new JsonFile(EnglishTranslator::make(), $this->dir.'/composer.json')))->all();
    }

    public function test_the_previous_contents_are_kept_once_with_the_files_own_mode(): void
    {
        $file = $this->file('composer.json', ['minimum-stability' => 'stable', 'name' => 'flarum/flarum']);
        chmod($this->dir.'/composer.json', 0640);
        touch($this->dir.'/composer.json.extension-manager-backup-20260101-000000');

        $s = new Stability(EnglishTranslator::make(), $file);
        $s->set('beta', true);
        $s->set('RC', true);

        $backups = glob($this->dir.'/composer.json.extension-manager-backup*');
        $this->assertSame([$this->dir.'/composer.json.extension-manager-backup'], $backups, 'one copy, not one per write for ever');
        $this->assertStringContainsString('beta', (string) file_get_contents($backups[0]), 'the contents before the last write');
        $this->assertSame(0640, fileperms($backups[0]) & 0777);
        $this->assertSame(0640, fileperms($this->dir.'/composer.json') & 0777, 'a write never loosens the file');
    }

    /**
     * No copy of auth.json is kept: it holds credentials, and a backup made
     * with the default mode was readable by other local users. Copies left by
     * earlier versions are removed on the next write.
     */
    public function test_auth_json_is_never_copied_and_old_copies_go(): void
    {
        file_put_contents($this->dir.'/auth.json', json_encode(['bearer' => ['example.test' => 'old-secret']]));
        chmod($this->dir.'/auth.json', 0600);
        file_put_contents($this->dir.'/auth.json.extension-manager-backup-20260101-000000', '{"bearer":{"example.test":"old-secret"}}');

        (new AuthTokens(EnglishTranslator::make(), new JsonFile(EnglishTranslator::make(), $this->dir.'/auth.json')))->set('bearer', 'example.test', 'new-secret');

        $this->assertSame([$this->dir.'/auth.json'], glob($this->dir.'/auth.json*'));
        $this->assertSame(0600, fileperms($this->dir.'/auth.json') & 0777);
    }

    public function test_a_credential_in_a_repository_url_never_reaches_the_screen(): void
    {
        $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['repositories' => [
            ['type' => 'composer', 'url' => 'https://user:s3cret@repo.example.test'],
            ['type' => 'vcs', 'url' => 'https://ghp_token@github.com/a/private'],
            ['type' => 'vcs', 'url' => 'git@github.com:a/b.git'],
            'named' => ['type' => 'composer', 'url' => 'https://repo.example.test/plain'],
        ]]));

        $shown = json_encode($repos->all());
        $this->assertStringNotContainsString('s3cret', (string) $shown);
        $this->assertStringNotContainsString('ghp_token', (string) $shown);
        $this->assertSame(
            ['https://***@repo.example.test', 'https://***@github.com/a/private', 'git@github.com:a/b.git', 'https://repo.example.test/plain'],
            array_column($repos->all(), 'url')
        );

        // The screen removes by what it was shown.
        $repos->remove('https://***@repo.example.test');
        $this->assertCount(3, $repos->all());
        $this->assertStringContainsString('ghp_token', (string) file_get_contents($this->dir.'/composer.json'), 'the others are untouched');
    }

    /** A password with a raw @ in it is redacted whole, the way parse_url() and Composer split it. */
    public function test_a_password_containing_an_at_sign_is_redacted_whole(): void
    {
        $this->assertSame('https://***@repo.example.test/x', Repositories::redact('https://user:p@ss@repo.example.test/x'));
        // An @ in the query is not a user part; the value is masked as every query value is.
        $this->assertSame('https://repo.example.test/x?k=***', Repositories::redact('https://repo.example.test/x?k=a@b'));
        $this->assertSame('https://repo.example.test#a@b', Repositories::redact('https://repo.example.test#a@b'));
        $this->assertSame('ssh://git@github.com/a/b.git', Repositories::redact('ssh://git@github.com/a/b.git'));
        $this->assertSame('git@github.com:a/b.git', Repositories::redact('git@github.com:a/b.git'));
    }

    /** The extension's own requests need the URL as written; only all() is for the screen. */
    public function test_the_unredacted_urls_are_kept_for_internal_use(): void
    {
        $repos = new Repositories(EnglishTranslator::make(), $this->file('composer.json', ['repositories' => [
            ['type' => 'composer', 'url' => 'https://user:s3cret@repo.example.test'],
            'https://ghp_token@named.test' => ['type' => 'composer', 'url' => 'https://repo.example.test/plain'],
        ]]));

        $this->assertSame(['https://user:s3cret@repo.example.test', 'https://repo.example.test/plain'], array_column($repos->unredacted(), 'url'));
        $this->assertSame('https://ghp_token@named.test', $repos->unredacted()[1]['name']);
        $this->assertSame(['name', 'type', 'url', 'canonical'], array_keys($repos->all()[0]), 'all() keeps its shape');
        $this->assertSame('https://***@named.test', $repos->all()[1]['name']);
        $this->assertStringNotContainsString('s3cret', (string) json_encode($repos->all()));
    }

    public function test_writing_preserves_everything_else_in_the_file(): void
    {
        // The file holds the site's entire dependency list. Rewriting it must
        // change one key and leave the rest byte-identical in meaning.
        $original = [
            'name' => 'flarum/flarum',
            'require' => ['flarum/core' => '^2.0', 'ernestdefoe/bespoke' => 'dev-main'],
            'repositories' => [['type' => 'vcs', 'url' => 'https://github.com/a/b']],
            'minimum-stability' => 'stable',
        ];

        $s = new Stability(EnglishTranslator::make(), $this->file('composer.json', $original));
        $s->set('beta', true);

        $after = json_decode(file_get_contents($this->dir.'/composer.json'), true);

        $this->assertSame($original['require'], $after['require']);
        $this->assertSame($original['repositories'], $after['repositories']);
        $this->assertSame('flarum/flarum', $after['name']);
        $this->assertSame('beta', $after['minimum-stability']);
    }
}
