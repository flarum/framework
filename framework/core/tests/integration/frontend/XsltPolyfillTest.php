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
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class XsltPolyfillTest extends TestCase
{
    private function fetchForumHtml(): string
    {
        return $this->send(
            $this->request('GET', '/')
        )->getBody()->getContents();
    }

    #[Test]
    public function head_emits_xslt_polyfill_loader(): void
    {
        $body = $this->fetchForumHtml();

        $head = $this->extractHead($body);

        // The detector references XSLTProcessor and uses document.write
        // to synchronously inject the polyfill <script> when needed.
        $this->assertStringContainsString('XSLTProcessor', $head);
        $this->assertStringContainsString('document.write', $head);
        $this->assertStringContainsString('xslt-polyfill', $head);
    }

    #[Test]
    public function head_polyfill_loader_points_at_the_forum_route_not_the_assets_disk(): void
    {
        $head = $this->extractHead($this->fetchForumHtml());

        $this->assertStringContainsString(
            '"http://localhost/xslt-polyfill?v='.XsltPolyfill::version().'"',
            $head
        );
        $this->assertStringNotContainsString('/assets/xslt-polyfill', $head);
    }

    #[Test]
    public function head_polyfill_loader_is_short(): void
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

    #[Test]
    public function head_polyfill_loader_splits_its_closing_script_tag(): void
    {
        $body = $this->fetchForumHtml();
        $head = $this->extractHead($body);

        // The closing </script> for the written-out tag must be split
        // (`<\/script>`) so the outer <script> doesn't close early.
        $this->assertStringContainsString('<\/script', $head);
    }

    #[Test]
    public function route_serves_the_polyfill_as_javascript(): void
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

    #[Test]
    public function route_serves_the_polyfill_without_long_caching_for_another_version(): void
    {
        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v=0.0.1')
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringNotContainsString('immutable', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function route_answers_a_matching_etag_with_not_modified(): void
    {
        $first = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
        );
        $etag = $first->getHeaderLine('ETag');

        $this->assertNotEmpty($etag);

        $second = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
                ->withHeader('If-None-Match', $etag)
        );

        $this->assertEquals(304, $second->getStatusCode());
        $this->assertSame('', $second->getBody()->getContents());
    }

    #[Test]
    public function route_matches_the_etag_apache_deflate_sends_back(): void
    {
        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
                ->withHeader('If-None-Match', '"xslt-polyfill-'.XsltPolyfill::version().'-gzip"')
        );

        $this->assertEquals(304, $response->getStatusCode());
    }

    #[Test]
    public function not_modified_echoes_the_etag_apache_deflate_gave_the_client(): void
    {
        $tag = '"xslt-polyfill-'.XsltPolyfill::version().'-gzip"';

        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
                ->withHeader('If-None-Match', $tag)
        );

        $this->assertEquals(304, $response->getStatusCode());
        $this->assertSame($tag, $response->getHeaderLine('ETag'));
    }

    #[Test]
    public function responses_send_an_expires_header_matching_their_lifetime(): void
    {
        $current = $this->send($this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version()));
        $stale = $this->send($this->polyfillRequest('GET', '/xslt-polyfill?v=0.0.1'));

        $this->assertGreaterThan(time() + 300 * 24 * 3600, strtotime($current->getHeaderLine('Expires')));
        $this->assertLessThanOrEqual(time() + 300, strtotime($stale->getHeaderLine('Expires')));
        $this->assertGreaterThan(time(), strtotime($stale->getHeaderLine('Expires')));
    }

    #[Test]
    public function route_is_served_under_a_subfolder_install(): void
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

    #[Test]
    public function route_does_not_match_an_etag_list_without_ours(): void
    {
        $response = $this->send(
            $this->polyfillRequest('GET', '/xslt-polyfill?v='.XsltPolyfill::version())
                ->withHeader('If-None-Match', '"a,*", W/"other"')
        );

        $this->assertEquals(200, $response->getStatusCode());
    }

    #[Test]
    public function route_answers_head_with_headers_only(): void
    {
        $response = $this->send(
            $this->polyfillRequest('HEAD', '/xslt-polyfill?v='.XsltPolyfill::version())
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/javascript', $response->getHeaderLine('Content-Type'));
        $this->assertSame('', $response->getBody()->getContents());
    }

    #[Test]
    public function route_rejects_other_methods(): void
    {
        $response = $this->send(
            $this->polyfillRequest('POST', '/xslt-polyfill')
        );

        $this->assertStringStartsNotWith('text/javascript', $response->getHeaderLine('Content-Type'));
        $this->assertFalse($response->hasHeader('ETag'));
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
