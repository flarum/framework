<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Apply\Tree;
use Flarum\ExtensionManager\Config\AuthTokens;
use Flarum\ExtensionManager\Config\Repositories;
use Flarum\ExtensionManager\Host\PublicAddress;
use Flarum\ExtensionManager\Plan\SourceArchive;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use ZipArchive;

/**
 * Gets one package's archive and unpacks it into the staging area.
 *
 * Staging, never `vendor/`. Fetch is the long, failure-prone phase — a slow
 * mirror, a 404, a host that cuts the request — and none of that is allowed
 * anywhere near the tree the site is running from. By the time apply starts,
 * every file is already on disk and verified, so the only thing left is two
 * renames that cannot fail halfway.
 *
 * One package per call, because the driver's whole promise is that no single
 * request needs to be long.
 */
class Fetcher
{
    /**
     * The largest archive worked out from a git source that is downloaded.
     * Such an archive has no published checksum or size, so the cap is what
     * stops a wrong address from filling the disk.
     */
    public const MAX_SOURCE_ARCHIVE = 100 * 1024 * 1024;

    /**
     * Seconds one planning probe may take, per address. Planning asks each
     * address once and remembers the answer, so this bounds a request, not
     * the run: see ComposerSteps::findArchives().
     */
    public const PROBE_SECONDS = 5;

    public function __construct(
        protected TranslatorInterface $translator,
        protected ClientInterface $http,
        protected string $stagingDir,
        protected ?string $authPath = null,
    ) {
    }

    /**
     * @param array{url:string,type:string,reference:?string,shasum:?string,from?:string} $source
     *        `from: source` for an archive worked out from a git source; see archiveFor()
     */
    public function fetch(string $package, array $source): void
    {
        $target = $this->stagingDir.'/'.$this->safePath($package);

        if (is_dir($target)) {
            // Already staged by an earlier attempt. Fetch is idempotent because
            // the driver saves progress AFTER the work, so a process killed in
            // between will ask for this package again. unzip() only ever puts a
            // whole package under this name, so being there means being complete.
            return;
        }

        $fromSource = ($source['from'] ?? null) === 'source';
        $archive = $this->download($source['url'], $fromSource);

        try {
            if ($source['shasum'] !== null) {
                $actual = hash_file('sha1', $archive);

                /*
                 * Checked before anything is unpacked. A corrupted or
                 * substituted archive that reached the staging area would be
                 * applied by the next phase without further question — this is
                 * the only point where that can still be caught.
                 */
                if (! hash_equals($source['shasum'], (string) $actual)) {
                    throw new RuntimeException(
                        $this->translator->trans('flarum-extension-manager.api.fetch.checksum', ['package' => $package])
                    );
                }
            }

            $this->unzip($archive, $target, $package, $fromSource);
        } finally {
            @unlink($archive);
        }
    }

    /**
     * The first address worked out from a package's git source that answers
     * with a zip, or null when none does.
     *
     * Asked while planning, so a package that cannot be fetched stops the run
     * before anything is downloaded or moved. Only the first bytes are read:
     * a forge that answers a missing archive with an HTML page and 200 must
     * not pass, and the whole archive is the fetch phase's to download.
     *
     * @param array<string,mixed> $source the lock's `source` block
     */
    public function archiveFor(array $source): ?string
    {
        foreach (SourceArchive::candidates($source) as $url) {
            if ($this->answersWithZip($url)) {
                return $url;
            }
        }

        return null;
    }

    protected function answersWithZip(string $url): bool
    {
        $head = null;
        // A fresh one per hop: a redirect's own body is not the archive's.
        $sink = function () use (&$head) {
            $head?->close();
            $head = Utils::streamFor(fopen('php://temp', 'w+b'));

            return new CappedStream($head, 4);
        };

        try {
            $status = $this->sourceGet($url, $sink, self::PROBE_SECONDS)['status'];
            $head?->rewind();
            $bytes = $head?->read(4);
        } catch (GuzzleException|RuntimeException) {
            // Unreachable, refused, a private address, or a body that stopped
            // partway: this address does not answer, and the next one is
            // tried. The plan names the package if none does.
            return false;
        } finally {
            $head?->close();
        }

        return $status === 200 && $bytes === "PK\x03\x04";
    }

    protected function download(string $url, bool $fromSource = false): string
    {
        /*
         * Composer's own rule (secure-http): an archive is fetched over HTTPS
         * or not at all, and a redirect may not leave HTTPS either.
         */
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.not_https', ['url' => $url]));
        }

        if ($fromSource) {
            return $this->downloadFromSource($url);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'mw-');
        $headers = $this->authHeaders($url);
        $code = 0;
        $err = '';
        $options = [
            'sink' => $tmp,
            'timeout' => 300,
            'connect_timeout' => 20,
            'http_errors' => false,
            /*
             * Guzzle drops the Authorization header when a redirect leaves
             * the origin, as GitHub's api.github.com -> codeload.github.com
             * does, so a token is only ever sent to the host it is for.
             */
            'allow_redirects' => ['max' => 5, 'protocols' => ['https'], 'referer' => false],
            'headers' => ['User-Agent' => 'The Extension Manager'] + $headers,
        ];

        try {
            $code = $this->http->request('GET', $url, $options)->getStatusCode();
        } catch (GuzzleException $e) {
            $err = $e->getMessage();
        }

        return $this->downloaded($tmp, $url, $code, $headers !== [], $err);
    }

    /**
     * An archive worked out from a git source, into a temporary file of at
     * most MAX_SOURCE_ARCHIVE bytes, counted while it is written.
     */
    protected function downloadFromSource(string $url): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'mw-');
        $code = 0;
        $err = '';
        $file = null;
        // Opened with w+ on every hop, so a redirect's body is overwritten.
        $sink = function () use (&$file, $tmp) {
            $file?->close();
            $file = Utils::streamFor(fopen($tmp, 'w+b'));

            return new CappedStream($file, $this->maxArchiveBytes());
        };

        try {
            $hop = $this->sourceGet($url, $sink, 300);
            $file?->close();
            $code = $hop['status'];

            if ($hop['full']) {
                throw $this->tooLarge($url);
            }
        } catch (GuzzleException $e) {
            $err = $e->getMessage();
        } catch (\Throwable $e) {
            // A refused address or redirect, or the cap: nothing is kept.
            $file?->close();
            @unlink($tmp);

            throw $e;
        }

        $file?->close();

        return $this->downloaded($tmp, $url, $code, $this->authHeaders($url) !== [], $err);
    }

    /** The temporary file, or the reason the download failed, with the file removed. */
    protected function downloaded(string $tmp, string $url, int $code, bool $authenticated, string $err): string
    {
        if ($code === 0 || $code >= 400) {
            @unlink($tmp);

            /*
             * A 404 from a protected repository means "not authenticated", not
             * "does not exist": GitHub hides protected resources behind 404
             * rather than 403. Saying so saves the hour it otherwise costs to
             * work out that the commit is fine and the token is not.
             */
            $hint = $code === 404 && ! $authenticated
                ? ' '.$this->translator->trans('flarum-extension-manager.api.fetch.private_hint')
                : '';

            // The URL can carry a repository token, and this message is kept in
            // the run's log and history, so every URL in it is redacted. Guzzle's
            // own error text quotes the URL too.
            throw new RuntimeException(Repositories::redactUrls(
                $this->translator->trans('flarum-extension-manager.api.fetch.download_failed', ['url' => $url, 'code' => (string) $code]).$hint.($err ? " $err" : '')
            ));
        }

        return $tmp;
    }

    /**
     * GET an address worked out from a git source, one hop at a time.
     *
     * Not Guzzle's redirects: every hop, the first included, connects to an
     * address that was checked, so the check and the connection cannot see
     * different DNS answers. HTTPS only, at most five redirects, a credential
     * only for the hop's own host, and a new sink per hop so a redirect's body
     * is never taken for the archive.
     *
     * @param \Closure(): CappedStream $sink
     * @return array{status:int, full:bool}
     */
    protected function sourceGet(string $url, \Closure $sink, int $timeout): array
    {
        for ($hop = 0; $hop <= 5; $hop++) {
            if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.not_https', ['url' => Repositories::redactUrls($url)]));
            }

            $status = 0;
            $location = '';
            $full = false;
            $options = [
                'sink' => $sink(),
                'timeout' => $timeout,
                'connect_timeout' => min($timeout, 20),
                'http_errors' => false,
                'allow_redirects' => false,
                'headers' => ['User-Agent' => 'The Extension Manager'] + $this->authHeaders($url),
                'on_headers' => function (ResponseInterface $response) use (&$status, &$location) {
                    $status = $response->getStatusCode();
                    $location = $response->getHeaderLine('Location');
                },
            ];
            [$target, $options] = $this->pinned($url, $options);

            try {
                $status = $this->http->request('GET', $target, $options)->getStatusCode();
            } catch (CappedStreamFull) {
                $full = true;
            } catch (GuzzleException $e) {
                if (! $e->getPrevious() instanceof CappedStreamFull) {
                    throw $e;
                }

                $full = true;
            }

            if (! in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
                return ['status' => $status, 'full' => $full];
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
        }

        throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.download_failed', ['url' => Repositories::redactUrls($url), 'code' => 'redirect']));
    }

    /**
     * The request bound to one checked public address of its host: cURL is
     * told the address (CURLOPT_RESOLVE); without cURL, Guzzle's stream
     * handler connects to the address itself, with the host name kept for the
     * Host header and the certificate check.
     *
     * @param array<string,mixed> $options
     * @return array{0:string, 1:array<string,mixed>}
     */
    protected function pinned(string $url, array $options): array
    {
        $uri = new Uri($url);
        $host = trim(strtolower($uri->getHost()), '[]');
        $ip = $this->publicAddress($host);
        $port = $uri->getPort() ?? 443;
        $literal = str_contains($ip, ':') ? "[$ip]" : $ip;

        if ($this->hasCurl()) {
            $options['curl'] = [CURLOPT_RESOLVE => ["$host:$port:$literal"]];

            return [$url, $options];
        }

        $options['headers']['Host'] = $uri->getAuthority() === '' ? $host : (string) preg_replace('/^[^@]*@/', '', $uri->getAuthority());
        $options['stream_context'] = ['ssl' => ['peer_name' => $host]];

        return [(string) $uri->withHost($literal), $options];
    }

    /**
     * The first address of a host, once every address it has is public: a
     * package's source must not be able to point the server at its own
     * network. A host with no address cannot be connected to either.
     */
    protected function publicAddress(string $host): string
    {
        $addresses = $this->addresses($host);

        foreach ($addresses as $ip) {
            if (! PublicAddress::isPublic($ip)) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.private_address', ['host' => $host]));
            }
        }

        if ($addresses === []) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.download_failed', ['url' => $host, 'code' => 'DNS']));
        }

        return $addresses[0];
    }

    /** @return list<string> */
    protected function addresses(string $host): array
    {
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host === '' ? [] : [$host];
        }

        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_merge($v4, $v6));
    }

    protected function maxArchiveBytes(): int
    {
        return self::MAX_SOURCE_ARCHIVE;
    }

    protected function hasCurl(): bool
    {
        return extension_loaded('curl');
    }

    protected function tooLarge(string $url): RuntimeException
    {
        return new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.too_large', [
            'url' => Repositories::redactUrls($url),
            'size' => (string) round($this->maxArchiveBytes() / 1024 / 1024),
        ]));
    }

    /**
     * The credential for exactly this URL's host; see AuthTokens::authorization().
     *
     * @return array<string,string>
     */
    protected function authHeaders(string $url): array
    {
        $authorization = AuthTokens::authorization($this->auth(), $url);

        return $authorization === null ? [] : ['Authorization' => $authorization];
    }

    /** @return array<string,mixed> */
    protected function auth(): array
    {
        if ($this->authPath === null || ! is_file($this->authPath)) {
            return [];
        }

        return (array) json_decode((string) file_get_contents($this->authPath), true);
    }

    /**
     * Archives from GitHub and friends wrap everything in a single generated
     * top-level directory whose name nobody should depend on. It is stripped, so
     * what lands in staging is the package itself and the apply phase can move
     * it straight into place.
     *
     * An archive worked out from a git source has no checksum to check, so it
     * must at least be the package that was asked for: everything under one
     * folder, and a composer.json there that names this package.
     */
    protected function unzip(string $archive, string $target, string $package, bool $fromSource = false): void
    {
        $zip = new ZipArchive();

        if ($zip->open($archive) !== true) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.not_archive', ['package' => $package]));
        }

        $root = $this->commonRoot($zip);

        if ($fromSource) {
            $this->isThePackage($zip, $root, $package);
        }

        /*
         * Unpacked beside the target and renamed into place when complete. A
         * process killed mid-unzip leaves only the partial, which the next
         * attempt clears; unpacking straight into the target left a package
         * that looked staged (composer.json is usually among the first entries)
         * and was applied with files missing.
         */
        $partial = Tree::partial($target);
        $this->deleteTree($partial);

        if (! mkdir($partial, 0775, true) && ! is_dir($partial)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.staging_failed', ['package' => $package]));
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $rel = $root === null ? $name : substr($name, strlen($root));

            if ($rel === '' || str_ends_with($rel, '/')) {
                continue;
            }

            // An archive is untrusted input, and "../" inside an entry name is
            // the oldest way out of a target directory there is. Checked per
            // segment, so a file such as `a..b.js` is still allowed.
            if (in_array('..', preg_split('#[/\\\\]#', $rel) ?: [], true)) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.path_escapes', ['package' => $package]));
            }

            $to = $partial.'/'.$rel;

            if (! is_dir(dirname($to)) && ! @mkdir(dirname($to), 0775, true) && ! is_dir(dirname($to))) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.create_failed', ['path' => dirname($to)]));
            }

            $stream = $zip->getStream($name);

            if ($stream === false) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.read_entry_failed', ['name' => $name, 'package' => $package]));
            }

            $written = file_put_contents($to, $stream);
            fclose($stream);

            if ($written === false) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.staging_failed', ['package' => $package]));
            }
        }

        $zip->close();

        $this->deleteTree($target);

        if (! @rename($partial, $target)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.staging_failed', ['package' => $package]));
        }
    }

    protected function isThePackage(ZipArchive $zip, ?string $root, string $package): void
    {
        if ($root === null) {
            $zip->close();

            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.not_one_folder', ['package' => $package]));
        }

        $json = json_decode((string) $zip->getFromName($root.'composer.json'), true);
        $named = is_array($json) && is_string($json['name'] ?? null) ? $json['name'] : '';

        if (strtolower($named) !== strtolower($package)) {
            $zip->close();

            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fetch.wrong_package', ['package' => $package, 'named' => $named === '' ? '?' : $named]));
        }
    }

    /** The single wrapping directory, if every entry shares one. */
    protected function commonRoot(ZipArchive $zip): ?string
    {
        $root = null;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $slash = strpos($name, '/');

            if ($slash === false) {
                return null;                       // a file at the top level
            }

            $first = substr($name, 0, $slash + 1);

            if ($root === null) {
                $root = $first;
            } elseif ($root !== $first) {
                return null;                       // more than one top-level entry
            }
        }

        return $root;
    }

    protected function safePath(string $package): string
    {
        foreach (explode('/', $package) as $part) {
            if (! preg_match('/^[A-Za-z0-9._-]+$/', $part) || $part === '.' || $part === '..') {
                throw new RuntimeException("Refusing to stage a package named: $package");
            }
        }

        return $package;
    }

    protected function deleteTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
