<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Foundation\ErrorHandling;

use Flarum\Foundation\ErrorHandling\HandledError;
use Flarum\Foundation\ErrorHandling\PlainTextFormatter;
use Flarum\Testing\unit\TestCase;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class PlainTextFormatterTest extends TestCase
{
    #[Test]
    public function unknown_errors_show_the_exception_and_its_trace(): void
    {
        $response = (new PlainTextFormatter())->format(
            HandledError::unknown(new RuntimeException('Something broke')),
            (new ServerRequest())->withHeader('Accept', 'text/html')
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith(RuntimeException::class.': Something broke', (string) $response->getBody());
        $this->assertStringContainsString(__FUNCTION__, (string) $response->getBody());
    }

    #[Test]
    public function known_errors_show_only_what_their_status_means(): void
    {
        $response = (new PlainTextFormatter())->format(
            new HandledError(new RuntimeException('Internal detail'), 'method_not_allowed', 405),
            new ServerRequest()
        );

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('Method Not Allowed', (string) $response->getBody());
    }
}
