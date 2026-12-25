<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Plan\SourceArchive;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Tests\Unreached;
use Flarum\ExtensionManager\Work\Fetcher;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use ZipArchive;

/**
 * Packages whose lock entry has a git source and no dist (everything Packagist
 * serves from a Forgejo, Gitea, Codeberg or self-hosted GitLab): the address
 * worked out from the source, and the checks that stand in for a checksum.
 */
class SourceArchiveTest extends TestCase
{
    private const COMMIT = '2c40f51265e42ae7b8bdb344ebfc2634b21503fa';

    private string $dir;

    /** @var list<array{request: RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/em-source-archive-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/staging', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    // ── the address ─────────────────────────────────────────────────────

    public function test_a_forgejo_source_gives_its_archive_address_first_and_gitlabs_second(): void
    {
        $this->assertSame([
            'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::COMMIT.'.zip',
            'https://linkrobins.com/KBExit/flarum-warble/-/archive/'.self::COMMIT.'/flarum-warble-'.self::COMMIT.'.zip',
        ], SourceArchive::candidates($this->git('https://linkrobins.com/KBExit/flarum-warble.git')));
    }

    public function test_a_subgroup_and_a_port_are_kept(): void
    {
        $this->assertSame(
            'https://git.example.org:8443/group/sub/repo/-/archive/'.self::COMMIT.'/repo-'.self::COMMIT.'.zip',
            SourceArchive::candidates($this->git('https://git.example.org:8443/group/sub/repo'))[1]
        );
    }

    public function test_credentials_in_the_source_never_reach_the_address(): void
    {
        $this->assertStringStartsWith('https://forge.example/', SourceArchive::candidates($this->git('https://user:token@forge.example/a/b.git'))[0]);
    }

    public function test_only_a_full_commit_is_ever_archived(): void
    {
        foreach (['v2.0.1', 'main', '2c40f51', strtoupper(self::COMMIT).'X', ''] as $ref) {
            $this->assertSame([], SourceArchive::candidates($this->git('https://forge.example/a/b.git', $ref)), $ref);
        }

        $this->assertNotSame([], SourceArchive::candidates($this->git('https://forge.example/a/b.git', str_repeat('ab', 32))), 'a SHA-256 repository');
    }

    public function test_anything_but_https_git_gives_no_address(): void
    {
        foreach ([
            $this->git('http://forge.example/a/b.git'),
            $this->git('git@forge.example:a/b.git'),
            $this->git('ssh://git@forge.example/a/b.git'),
            $this->git('https://forge.example/b.git'),
            $this->git('https://forge.example/a/../b.git'),
            $this->git('https://forge.example/a/b.git?x=1'),
            ['type' => 'hg', 'url' => 'https://forge.example/a/b', 'reference' => self::COMMIT],
        ] as $source) {
            $this->assertSame([], SourceArchive::candidates($source), (string) $source['url']);
        }
    }

    // ── asked while planning ────────────────────────────────────────────

    public function test_the_first_address_that_answers_with_a_zip_is_kept(): void
    {
        $zip = $this->zip(['flarum-warble/composer.json' => '{"name":"kbexit/warble"}']);
        $forgejo = 'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::COMMIT.'.zip';

        $this->assertSame($forgejo, $this->fetcher([$forgejo => [200, $zip]])->archiveFor($this->git('https://linkrobins.com/KBExit/flarum-warble.git')));
    }

    public function test_a_gitlab_answers_on_its_own_address(): void
    {
        $zip = $this->zip(['repo/composer.json' => '{"name":"a/repo"}']);
        $gitlab = 'https://git.example.org/a/repo/-/archive/'.self::COMMIT.'/repo-'.self::COMMIT.'.zip';

        $this->assertSame($gitlab, $this->fetcher([$gitlab => [200, $zip]])->archiveFor($this->git('https://git.example.org/a/repo.git')));
        $this->assertCount(2, $this->sent, 'the Forgejo address was asked first');
    }

    public function test_an_html_page_with_200_is_not_a_zip(): void
    {
        $page = '<!DOCTYPE html><html><body>Not found</body></html>';

        $this->assertNull($this->fetcher(['*' => [200, $page]])->archiveFor($this->git('https://forge.example/a/b.git')));
    }

    public function test_nothing_answering_gives_no_address(): void
    {
        $this->assertNull($this->fetcher([])->archiveFor($this->git('https://forge.example/a/b.git')));
        $this->assertNull($this->fetcher([])->archiveFor($this->git('https://forge.example/a/b.git', 'v1.0.0')));
    }

    public function test_a_source_on_a_private_network_is_never_asked(): void
    {
        $zip = $this->zip(['b/composer.json' => '{"name":"a/b"}']);

        foreach (['https://127.0.0.1/a/b.git', 'https://[::1]/a/b.git', 'https://10.0.0.5/a/b.git', 'https://169.254.169.254/a/b.git', 'https://internal.example/a/b.git'] as $url) {
            $this->assertNull($this->fetcher(['*' => [200, $zip]], addresses: ['internal.example' => ['192.168.1.20']])->archiveFor($this->git($url)), $url);
            $this->assertSame([], $this->sent, $url);
        }
    }

    public function test_a_redirect_into_a_private_network_is_not_followed(): void
    {
        $zip = $this->zip(['b/composer.json' => '{"name":"a/b"}']);
        $first = 'https://forge.example/a/b/archive/'.self::COMMIT.'.zip';

        $fetcher = $this->fetcher([$first => [302, '', ['Location' => 'https://169.254.169.254/latest']], '*' => [200, $zip]]);

        $this->assertSame(
            'https://forge.example/a/b/-/archive/'.self::COMMIT.'/b-'.self::COMMIT.'.zip',
            $fetcher->archiveFor($this->git('https://forge.example/a/b.git'))
        );
        $this->assertNotContains('169.254.169.254', array_map(fn ($s) => $s['request']->getUri()->getHost(), $this->sent));
    }

    public function test_a_token_goes_only_to_the_sources_own_host(): void
    {
        $zip = $this->zip(['b/composer.json' => '{"name":"a/b"}']);
        $auth = ['http-basic' => ['forge.example' => ['username' => 'u', 'password' => 'p'], 'other.example' => ['username' => 'x', 'password' => 'y']]];
        $first = 'https://forge.example/a/b/archive/'.self::COMMIT.'.zip';

        $this->fetcher([$first => [302, '', ['Location' => 'https://cdn.example/a.zip']], '*' => [200, $zip]], $auth)->archiveFor($this->git('https://forge.example/a/b.git'));

        $this->assertSame('Basic '.base64_encode('u:p'), $this->sent[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('cdn.example', $this->sent[1]['request']->getUri()->getHost());
        $this->assertFalse($this->sent[1]['request']->hasHeader('Authorization'), 'dropped on the way to another host');
    }

    // ── fetched ─────────────────────────────────────────────────────────

    public function test_an_archive_of_the_package_is_staged_without_its_folder(): void
    {
        $this->fetchFromSource('kbexit/warble', ['flarum-warble-'.self::COMMIT.'/composer.json' => '{"name":"KBExit/Warble"}', 'flarum-warble-'.self::COMMIT.'/src/A.php' => '<?php']);

        $this->assertFileExists($this->dir.'/staging/kbexit/warble/composer.json');
        $this->assertFileExists($this->dir.'/staging/kbexit/warble/src/A.php');
    }

    public function test_an_archive_with_more_than_one_folder_at_the_top_is_refused(): void
    {
        $this->assertRefused('everything in one folder', ['a/composer.json' => '{"name":"kbexit/warble"}', 'b/x.php' => '<?php']);
        $this->assertRefused('everything in one folder', ['composer.json' => '{"name":"kbexit/warble"}']);
    }

    public function test_an_archive_of_some_other_package_is_refused(): void
    {
        $this->assertRefused('holds kbexit/other instead', ['w/composer.json' => '{"name":"kbexit/other"}']);
        $this->assertRefused('holds ? instead', ['w/README.md' => 'no composer.json']);
    }

    public function test_an_archive_larger_than_the_cap_is_never_kept(): void
    {
        $fetcher = $this->fetcher(['*' => [200, $this->zip(['w/composer.json' => '{"name":"kbexit/warble"}']), ['Content-Length' => (string) (Fetcher::MAX_SOURCE_ARCHIVE + 1)]]]);

        try {
            $fetcher->fetch('kbexit/warble', $this->planned());

            throw new Unreached('an archive over the cap should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('larger than 100 MB', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->dir.'/staging/kbexit/warble');
    }

    public function test_an_html_page_in_place_of_the_archive_is_not_unpacked(): void
    {
        try {
            $this->fetcher(['*' => [200, '<html>Sign in</html>']])->fetch('kbexit/warble', $this->planned());

            throw new Unreached('an HTML page should not unpack');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not a readable archive', $e->getMessage());
        }
    }

    public function test_a_dist_archive_is_not_held_to_the_source_checks(): void
    {
        // GitHub's zipballs and Packagist's dists keep the rules they had.
        $this->fetcher(['*' => [200, $this->zip(['composer.json' => '{"name":"a/b"}'])]])->fetch('a/b', [
            'url' => 'https://example.test/a.zip', 'type' => 'zip', 'reference' => null, 'shasum' => null,
        ]);

        $this->assertFileExists($this->dir.'/staging/a/b/composer.json');
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string,string> */
    private function git(string $url, string $ref = self::COMMIT): array
    {
        return ['type' => 'git', 'url' => $url, 'reference' => $ref];
    }

    private function planned(): array
    {
        return ['url' => 'https://linkrobins.com/KBExit/flarum-warble/archive/'.self::COMMIT.'.zip', 'type' => 'zip', 'reference' => self::COMMIT, 'shasum' => null, 'from' => 'source'];
    }

    /** @param array<string,string> $entries */
    private function fetchFromSource(string $package, array $entries): void
    {
        $this->fetcher(['*' => [200, $this->zip($entries)]])->fetch($package, $this->planned());
    }

    /** @param array<string,string> $entries */
    private function assertRefused(string $why, array $entries): void
    {
        try {
            $this->fetchFromSource('kbexit/warble', $entries);

            throw new Unreached('should have been refused: '.$why);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($why, $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->dir.'/staging/kbexit/warble');
    }

    /** @param array<string,string> $entries */
    private function zip(array $entries): string
    {
        $path = $this->dir.'/'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, $content);
        }

        $zip->close();

        return (string) file_get_contents($path);
    }

    /**
     * A Fetcher answering url => [status, body, headers] ('*' for any other
     * address, 404 if none), with DNS answered from $addresses.
     *
     * @param array<string,array{0:int,1:string,2?:array<string,string>}> $answers
     * @param array<string,list<string>> $addresses
     */
    private function fetcher(array $answers, ?array $auth = null, array $addresses = []): Fetcher
    {
        $this->sent = [];
        $stack = HandlerStack::create(function (RequestInterface $request, array $options) use ($answers) {
            [$status, $body, $headers] = ($answers[(string) $request->getUri()] ?? $answers['*'] ?? [404, 'Not found']) + [2 => []];
            $response = new Response($status, $headers, $body);

            if (isset($options['on_headers'])) {
                try {
                    $options['on_headers']($response);
                } catch (\Throwable $e) {
                    return Create::rejectionFor(new \GuzzleHttp\Exception\RequestException('An error was encountered during the on_headers event', $request, $response, $e));
                }
            }

            if (isset($options['sink']) && is_string($options['sink'])) {
                file_put_contents($options['sink'], $body);
            }

            return Create::promiseFor($response);
        });
        $stack->push(Middleware::history($this->sent));

        $authPath = null;

        if ($auth !== null) {
            $authPath = $this->dir.'/auth.json';
            file_put_contents($authPath, json_encode($auth));
        }

        return new class(EnglishTranslator::make(), new Client(['handler' => $stack]), $this->dir.'/staging', $authPath, $addresses) extends Fetcher {
            public function __construct($translator, $http, $staging, $auth, private array $dns)
            {
                parent::__construct($translator, $http, $staging, $auth);
            }

            protected function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->dns[$host] ?? ['203.0.113.10']);
            }
        };
    }
}
