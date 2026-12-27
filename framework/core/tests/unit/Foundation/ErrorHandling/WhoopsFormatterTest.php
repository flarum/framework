<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Foundation\ErrorHandling;

use Flarum\Foundation\ErrorHandling\HandledError;
use Flarum\Foundation\ErrorHandling\ViewFormatter;
use Flarum\Foundation\ErrorHandling\WhoopsFormatter;
use Flarum\Testing\unit\TestCase;
use Laminas\Diactoros\ServerRequest;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class WhoopsFormatterTest extends TestCase
{
    private const string MESSAGE = 'Something <b>broke</b> & "burned"';

    /**
     * PHPUnit runs on the command line, where every format is plain text, so the
     * tests that look at a format say they are on a web server.
     */
    private function format(?string $accept, string $sapi = 'fpm-fcgi', int $status = 500): ResponseInterface
    {
        $request = new ServerRequest([], [], '/', 'GET');

        if ($accept !== null) {
            $request = $request->withHeader('Accept', $accept);
        }

        return (new WhoopsFormatter(m::mock(ViewFormatter::class), $sapi))
            ->format(new HandledError(new RuntimeException(self::MESSAGE), 'unknown', $status), $request);
    }

    #[Test]
    public function errors_that_are_not_reported_use_the_view_formatter(): void
    {
        $error = new HandledError(new RuntimeException(), 'not_found', 404);
        $request = new ServerRequest();
        $response = m::mock(ResponseInterface::class);

        $viewFormatter = m::mock(ViewFormatter::class);
        $viewFormatter->shouldReceive('format')->once()->with($error, $request)->andReturn($response);

        $this->assertSame($response, (new WhoopsFormatter($viewFormatter))->format($error, $request));
    }

    #[Test]
    #[DataProvider('acceptHeaders')]
    public function format_follows_the_accept_header(?string $accept, string $contentType): void
    {
        $this->assertSame($contentType, $this->format($accept)->getHeaderLine('Content-Type'));
    }

    public static function acceptHeaders(): array
    {
        return [
            'no header' => [null, 'text/html'],
            'a browser' => ['text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,*/*;q=0.8', 'text/html'],
            'XHTML' => ['application/xhtml+xml', 'text/html'],
            'JSON' => ['application/json', 'application/json'],
            'text/json' => ['text/json', 'application/json'],
            'any text' => ['text/*', 'text/html'],
            'any application type, but not HTML' => ['application/*, text/html;q=0', 'application/json'],
            'JSON, then any text' => ['application/json, text/*', 'application/json'],
            'JSON, then plain text, then anything' => ['application/json, text/plain, */*', 'application/json'],
            'XML' => ['application/xml', 'application/xml'],
            'text/xml' => ['text/xml', 'application/xml'],
            'plain text' => ['text/plain', 'text/plain'],
            'anything' => ['*/*', 'text/plain'],
            'nothing we have' => ['image/png', 'text/plain'],
            'malformed' => ['foo', 'text/plain'],
            'a higher quality listed later' => ['text/html;q=0.1, application/json', 'application/json'],
        ];
    }

    #[Test]
    public function html_is_the_whoops_page(): void
    {
        $body = (string) $this->format('text/html')->getBody();

        $this->assertStringStartsWith('<!DOCTYPE html>', $body);
        $this->assertStringContainsString('Whoops container', $body);
        $this->assertStringContainsString(htmlspecialchars(self::MESSAGE), $body);
        $this->assertStringNotContainsString(self::MESSAGE, $body);
    }

    #[Test]
    public function json_includes_the_trace(): void
    {
        $error = json_decode((string) $this->format('application/json')->getBody(), true, flags: JSON_THROW_ON_ERROR)['error'];

        $this->assertSame(RuntimeException::class, $error['type']);
        $this->assertSame(self::MESSAGE, $error['message']);
        $this->assertContains(__FUNCTION__, array_column($error['trace'], 'function'));
    }

    #[Test]
    public function xml_includes_the_trace(): void
    {
        $xml = simplexml_load_string((string) $this->format('application/xml')->getBody());

        $this->assertNotFalse($xml);
        $this->assertSame(RuntimeException::class, (string) $xml->error->type);
        $this->assertSame(self::MESSAGE, (string) $xml->error->message);
        $this->assertNotEmpty($xml->xpath('//trace/*/function[.="'.__FUNCTION__.'"]'));
    }

    #[Test]
    public function plain_text_includes_the_trace(): void
    {
        $body = (string) $this->format('text/plain')->getBody();

        $this->assertStringStartsWith(RuntimeException::class.': '.self::MESSAGE, $body);
        $this->assertStringContainsString(__FUNCTION__, $body);
    }

    #[Test]
    #[DataProvider('commandLineAcceptHeaders')]
    public function the_command_line_always_gets_plain_text(string $accept): void
    {
        $response = $this->format($accept, 'cli');

        $this->assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith(RuntimeException::class.': '.self::MESSAGE, (string) $response->getBody());
    }

    public static function commandLineAcceptHeaders(): array
    {
        return [['text/html'], ['application/json'], ['application/xml'], ['text/plain']];
    }

    #[Test]
    public function the_status_code_is_the_errors(): void
    {
        $this->assertSame(503, $this->format('text/html', status: 503)->getStatusCode());
    }

    #[Test]
    public function nothing_is_sent_to_the_output(): void
    {
        $this->expectOutputString('');

        $this->format('text/html');
    }
}
