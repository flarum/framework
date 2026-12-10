<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\frontend;

use Flarum\Formatter\XsltPolyfill;
use Flarum\Testing\integration\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class XsltPolyfillTest extends TestCase
{
    private function fetchForumHtml(): string
    {
        return $this->send(
            $this->request('GET', '/')
        )->getBody()->getContents();
    }

    /**
     * @test
     */
    public function head_emits_xslt_polyfill_loader()
    {
        $body = $this->fetchForumHtml();

        $head = $this->extractHead($body);

        // The detector references XSLTProcessor and uses document.write
        // to synchronously inject the polyfill <script> when needed.
        $this->assertStringContainsString('XSLTProcessor', $head);
        $this->assertStringContainsString('document.write', $head);
        $this->assertStringContainsString('xslt-polyfill', $head);
    }

    /**
     * @test
     */
    public function head_polyfill_loader_points_at_the_forum_route_not_the_assets_disk()
    {
        $head = $this->extractHead($this->fetchForumHtml());

        $this->assertStringContainsString(
            '"http://localhost/xslt-polyfill?v='.XsltPolyfill::version().'"',
            $head
        );
        $this->assertStringNotContainsString('/assets/xslt-polyfill', $head);
    }

    /**
     * @test
     */
    public function head_polyfill_loader_is_short()
    {
        $body = $this->fetchForumHtml();
        $head = $this->extractHead($body);

        // The detector + document.write call should stay tiny — guard
        // against accidentally re-introducing inline polyfill content.
        // Find the polyfill <script>. We use a non-greedy .*? to span the
        // inline JS even though it itself contains < (e.g. `<\/script>`).
        if (! preg_match('/<script>\(function\(\)\{try\{if\(typeof XSLTProcessor.*?<\/script>/s', $head, $m)) {
            $this->fail('Could not find polyfill loader script in head.');
        }

        $this->assertLessThan(500, strlen($m[0]), 'Polyfill loader script grew to '.strlen($m[0]).' bytes; expected under 500.');
    }

    /**
     * @test
     */
    public function head_polyfill_loader_splits_its_closing_script_tag()
    {
        $body = $this->fetchForumHtml();
        $head = $this->extractHead($body);

        // The closing </script> for the written-out tag must be split
        // (`<\/script>`) so the outer <script> doesn't close early.
        $this->assertStringContainsString('<\/script', $head);
    }

    /**
     * @test
     */
    public function route_serves_the_polyfill_as_javascript()
    {
        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/javascript', $response->getHeaderLine('Content-Type'));
        $this->assertEquals('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('immutable', $response->getHeaderLine('Cache-Control'));
        $this->assertStringContainsString('public', $response->getHeaderLine('Cache-Control'));
        $this->assertFalse($response->hasHeader('Set-Cookie'), 'The polyfill response must not start a session.');
        $this->assertSame(
            file_get_contents(XsltPolyfill::findSource().'/xslt-polyfill.min.js'),
            $response->getBody()->getContents()
        );
    }

    /**
     * @test
     */
    public function route_serves_the_polyfill_without_long_caching_for_another_version()
    {
        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v=0.0.1')
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringNotContainsString('immutable', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * @test
     */
    public function route_does_not_cache_an_unversioned_request_for_long()
    {
        $response = $this->send($this->polyfillRequest('GET', '/xslt-polyfill'));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame('public, max-age=300', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * @test
     */
    public function route_answers_not_modified_since_the_file_changed()
    {
        $lastModified = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
        )->getHeaderLine('Last-Modified');

        $this->assertNotEmpty($lastModified);

        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
                ->withHeader('If-Modified-Since', $lastModified)
        );

        $this->assertEquals(304, $response->getStatusCode());
        $this->assertSame('', $response->getBody()->getContents());
    }

    /**
     * @test
     */
    public function route_serves_the_file_to_a_copy_older_than_it()
    {
        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
                ->withHeader('If-Modified-Since', 'Thu, 01 Jan 1970 00:00:01 GMT')
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * @test
     */
    public function route_sends_no_etag_for_servers_to_rewrite()
    {
        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
        );

        $this->assertFalse($response->hasHeader('ETag'));
    }

    /**
     * @test
     */
    public function responses_send_an_expires_header_matching_their_lifetime()
    {
        $current = $this->send($this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version()));
        $stale = $this->send($this->polyfillRequest('GET', '/xslt-polyfill?v=0.0.1'));

        $this->assertGreaterThan(time() + 300 * 24 * 3600, strtotime($current->getHeaderLine('Expires')));
        $this->assertLessThanOrEqual(time() + 300, strtotime($stale->getHeaderLine('Expires')));
        $this->assertGreaterThan(time(), strtotime($stale->getHeaderLine('Expires')));
    }

    /**
     * @test
     */
    public function route_is_served_under_a_subfolder_install()
    {
        $this->config('url', 'http://localhost/forum');

        $head = $this->extractHead($this->send($this->request('GET', '/forum/'))->getBody()->getContents());
        $this->assertStringContainsString('"http://localhost/forum/xslt-polyfill?v=', $head);

        $response = $this->send(
            $this->polyfillRequest('GET', '/forum/xslt-polyfill?v='.XsltPolyfill::version())
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/javascript', $response->getHeaderLine('Content-Type'));
    }

    /**
     * @test
     */
    public function route_answers_head_with_headers_only()
    {
        $response = $this->send(
            $this->polyfillRequest('HEAD', '/xslt-polyfill?v='.XsltPolyfill::version())
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/javascript', $response->getHeaderLine('Content-Type'));
        $this->assertSame('', $response->getBody()->getContents());
    }

    /**
     * @test
     */
    public function route_rejects_other_methods()
    {
        $response = $this->send(
            $this->polyfillRequest('POST', '/xslt-polyfill')
        );

        $this->assertStringStartsNotWith('text/javascript', $response->getHeaderLine('Content-Type'));
    }

    /**
     * The test client doesn't fill query params from the URI the way a SAPI request does.
     */
    private function polyfillRequest(string $method, string $path): ServerRequestInterface
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);

        return $this->request($method, $path)->withQueryParams($query);
    }

    private function extractHead(string $html): string
    {
        if (preg_match('/<head[^>]*>(.*?)<\/head>/s', $html, $m)) {
            return $m[1];
        }

        $this->fail('Could not extract <head> from response HTML.');
    }
}
