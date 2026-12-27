<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Http\Middleware;

use Flarum\Http\Middleware\ParseJsonBody;
use Flarum\Testing\unit\TestCase;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ParseJsonBodyTest extends TestCase
{
    public static function bodies(): array
    {
        return [
            'JSON' => ['application/json', '{"a":1}', [], ['a' => 1]],
            'JSON, upper case type' => ['Application/JSON', '{"a":1}', [], ['a' => 1]],
            'JSON sent as plain text' => ['text/plain', '{"a":1}', [], ['a' => 1]],
            'JSON without a type' => ['', '{"a":1}', [], ['a' => 1]],
            'form' => ['application/x-www-form-urlencoded', 'a=1', ['a' => '1'], ['a' => '1']],
            'form field holding JSON' => ['application/x-www-form-urlencoded', '{"a":1}', ['{"a":1}' => ''], ['{"a":1}' => '']],
            // PHP leaves php://input empty for multipart requests.
            'multipart' => ['multipart/form-data; boundary=x', '', ['a' => '1'], ['a' => '1']],
            'multipart whose boundary contains "json"' => ['multipart/form-data; boundary=xJSONx', '', ['a' => '1'], ['a' => '1']],
            'multipart with only files' => ['multipart/form-data; boundary=x', '', [], []],
            'not JSON' => ['text/plain', 'hello', [], []],
            'invalid JSON' => ['application/json', '{"a":', [], []],
            'a JSON scalar' => ['application/json', '5', [], []],
            'a JSON scalar sent as plain text' => ['text/plain', '5', [], []],
            'empty' => ['', '', [], []],
        ];
    }

    #[Test]
    #[DataProvider('bodies')]
    public function it_parses(string $contentType, string $raw, array $parsed, array $expected): void
    {
        $this->assertSame($expected, $this->process($contentType, $raw, $parsed)->getParsedBody());
    }

    #[Test]
    public function a_body_not_declared_as_json_can_still_be_read(): void
    {
        $this->assertSame('{"a":1}', $this->process('text/plain', '{"a":1}')->getBody()->getContents());
    }

    private function process(string $contentType, string $raw, array $parsed = []): ServerRequestInterface
    {
        $request = (new ServerRequest())
            ->withHeader('Content-Type', $contentType)
            ->withBody((new StreamFactory())->createStream($raw))
            ->withParsedBody($parsed);

        $handler = new class implements RequestHandlerInterface {
            public ServerRequestInterface $request;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;

                return new EmptyResponse();
            }
        };

        (new ParseJsonBody())->process($request, $handler);

        return $handler->request;
    }
}
