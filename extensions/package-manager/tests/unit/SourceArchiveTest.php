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
            $this->assertNull($this->fetcher(['*' => [200, $zip]], addresses: ['internal.example' => ['93.184.216.34', '100.64.0.9']])->archiveFor($this->git($url)), $url);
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

    public function test_an_archive_larger_than_the_cap_stops_while_it_is_written(): void
    {
        // No Content-Length, as from a forge that streams: the cap still holds.
        $before = glob(sys_get_temp_dir().'/mw-*') ?: [];
        $fetcher = $this->fetcher(['*' => [200, str_repeat('x', 200 * 1024)]], cap: 64 * 1024);

        try {
            $fetcher->fetch('kbexit/warble', $this->planned());

            throw new Unreached('an archive over the cap should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Refusing to download', $e->getMessage());
            $this->assertStringContainsString('it is larger than', $e->getMessage());
        }

        $this->assertLessThanOrEqual(9, $this->chunks, 'stopped at the cap, not after the whole body');
        $this->assertDirectoryDoesNotExist($this->dir.'/staging/kbexit/warble');
        $this->assertSame($before, glob(sys_get_temp_dir().'/mw-*') ?: [], 'nothing left in the temporary folder');
    }

    public function test_the_probe_reads_four_bytes_and_stops(): void
    {
        $zip = $this->zip(['b/composer.json' => '{"name":"a/b"}']).str_repeat('x', 10 * 1024 * 1024);

        $this->assertNotNull($this->fetcher(['*' => [200, $zip]])->archiveFor($this->git('https://forge.example/a/b.git')));
        $this->assertSame(1, $this->chunks, 'one chunk of a 10 MB answer, not the whole of it');
    }

    public function test_a_body_that_fails_after_200_moves_on_to_the_next_address(): void
    {
        $zip = $this->zip(['b/composer.json' => '{"name":"a/b"}']);
        $forgejo = 'https://forge.example/a/b/archive/'.self::COMMIT.'.zip';

        $this->assertSame(
            'https://forge.example/a/b/-/archive/'.self::COMMIT.'/b-'.self::COMMIT.'.zip',
            $this->fetcher([$forgejo => [200, null], '*' => [200, $zip]])->archiveFor($this->git('https://forge.example/a/b.git'))
        );
    }

    public function test_every_hop_connects_to_the_address_that_was_checked(): void
    {
        $zip = $this->zip(['b/composer.json' => '{"name":"a/b"}']);
        $first = 'https://forge.example/a/b/archive/'.self::COMMIT.'.zip';

        $this->fetcher([$first => [302, '', ['Location' => 'https://cdn.example/a.zip']], '*' => [200, $zip]], addresses: [
            'forge.example' => ['93.184.216.34'],
            'cdn.example' => ['2606:4700::6810:84e5'],
        ])->archiveFor($this->git('https://forge.example/a/b.git'));

        $this->assertSame(['forge.example:443:93.184.216.34'], $this->options[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(['cdn.example:443:[2606:4700::6810:84e5]'], $this->options[1]['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($this->options[0]['allow_redirects'], 'redirects are followed hop by hop, each one checked');
    }

    public function test_without_curl_the_connection_goes_to_the_checked_address_by_number(): void
    {
        $this->fetcher(['*' => [200, $this->zip(['b/composer.json' => '{"name":"a/b"}'])]], addresses: ['forge.example' => ['93.184.216.34']], curl: false)
            ->archiveFor($this->git('https://forge.example/a/b.git'));

        $this->assertSame('93.184.216.34', $this->sent[0]['request']->getUri()->getHost());
        $this->assertSame('forge.example', $this->sent[0]['request']->getHeaderLine('Host'));
        $this->assertSame('forge.example', $this->options[0]['stream_context']['ssl']['peer_name']);
    }

    public function test_a_refused_redirect_leaves_no_temporary_file(): void
    {
        $before = glob(sys_get_temp_dir().'/mw-*') ?: [];
        $fetcher = $this->fetcher(['*' => [302, '', ['Location' => 'https://10.0.0.1/a.zip']]]);

        try {
            $fetcher->fetch('kbexit/warble', $this->planned());

            throw new Unreached('a redirect into a private network should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('private or local network', $e->getMessage());
        }

        $this->assertSame($before, glob(sys_get_temp_dir().'/mw-*') ?: []);
    }

    /** PHP's own filter flags let these through; they are not the public internet. */
    public function test_addresses_outside_the_public_internet_are_refused(): void
    {
        $gaps = ['100.64.0.1', '198.18.0.1', '64:ff9b::a00:1', '2001:db8::1'];

        foreach ($gaps as $ip) {
            $this->assertNotFalse(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE), "$ip passes PHP's filter");
        }

        foreach ([...$gaps, '::ffff:127.0.0.1', '10.0.0.1', '127.0.0.1', '169.254.169.254', '192.168.1.1', '224.0.0.1', '::1', 'fd00::1', 'fe80::1', '2002:a00:1::1'] as $ip) {
            $this->assertFalse(\Flarum\ExtensionManager\Host\PublicAddress::isPublic($ip), $ip);
        }

        foreach (['93.184.216.34', '8.8.8.8', '2606:4700::1', '::ffff:8.8.8.8', '64:ff9b::808:808'] as $ip) {
            $this->assertTrue(\Flarum\ExtensionManager\Host\PublicAddress::isPublic($ip), $ip);
        }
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

    /** @var list<array<string,mixed>> the options of each request, for the pinning checks */
    private array $options = [];

    /** How many chunks the fake server wrote into the sink before it was stopped. */
    private int $chunks = 0;

    /**
     * A Fetcher answering url => [status, body, headers] ('*' for any other
     * address, 404 if none), with DNS answered from $addresses. The body is
     * written into the sink in 8 KB chunks, as cURL does, so a full sink stops
     * it partway. A body of null fails after the headers, like a read that
     * times out.
     *
     * @param array<string,array{0:int,1:?string,2?:array<string,string>}> $answers
     * @param array<string,list<string>> $addresses
     */
    private function fetcher(array $answers, ?array $auth = null, array $addresses = [], int $cap = Fetcher::MAX_SOURCE_ARCHIVE, bool $curl = true): Fetcher
    {
        $this->sent = [];
        $this->options = [];
        $this->chunks = 0;
        $stack = HandlerStack::create(function (RequestInterface $request, array $options) use ($answers) {
            $this->options[] = $options;
            $this->sent[] = ['request' => $request];
            [$status, $body, $headers] = ($answers[(string) $request->getUri()] ?? $answers['*'] ?? [404, 'Not found']) + [2 => []];
            $response = new Response($status, $headers);

            if (isset($options['on_headers'])) {
                $options['on_headers']($response);
            }

            if ($body === null) {
                // With a sink, the transfer fails inside the request, as cURL's does;
                // streamed, the 200 arrives and the read of its body fails.
                if (isset($options['sink'])) {
                    return Create::rejectionFor(new \GuzzleHttp\Exception\ConnectException('Operation timed out after 5000 milliseconds', $request));
                }

                return Create::promiseFor($response->withBody(new class(\GuzzleHttp\Psr7\Utils::streamFor('')) implements \Psr\Http\Message\StreamInterface {
                        use \GuzzleHttp\Psr7\StreamDecoratorTrait;

                        /** @var \Psr\Http\Message\StreamInterface */
                        private $stream;

                        public function __construct(\Psr\Http\Message\StreamInterface $stream)
                        {
                            $this->stream = $stream;
                        }

                        public function eof(): bool
                        {
                            return false;
                        }

                        public function read($length): string
                        {
                            throw new RuntimeException('cURL error 28: Operation timed out after 5000 milliseconds');
                        }
                    }));
            }

            if (($options['sink'] ?? null) instanceof \Psr\Http\Message\StreamInterface) {
                foreach (str_split($body, 8192) ?: [] as $chunk) {
                    $this->chunks++;
                    $options['sink']->write($chunk);
                }

                return Create::promiseFor($response->withBody($options['sink']));
            }

            if (is_string($options['sink'] ?? null)) {
                file_put_contents($options['sink'], $body);
            }

            return Create::promiseFor($response->withBody(\GuzzleHttp\Psr7\Utils::streamFor($body)));
        });

        $authPath = null;

        if ($auth !== null) {
            $authPath = $this->dir.'/auth.json';
            file_put_contents($authPath, json_encode($auth));
        }

        return new class(EnglishTranslator::make(), new Client(['handler' => $stack]), $this->dir.'/staging', $authPath, $addresses, $cap, $curl) extends Fetcher {
            public function __construct($translator, $http, $staging, $auth, private array $dns, private int $cap, private bool $curl)
            {
                parent::__construct($translator, $http, $staging, $auth);
            }

            protected function addresses(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->dns[$host] ?? ['93.184.216.34']);
            }

            protected function maxArchiveBytes(): int
            {
                return $this->cap;
            }

            protected function hasCurl(): bool
            {
                return $this->curl;
            }
        };
    }
}
