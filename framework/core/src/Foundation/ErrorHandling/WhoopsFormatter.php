<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Foundation\ErrorHandling;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\TextResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Whoops\Handler\JsonResponseHandler;
use Whoops\Handler\PlainTextHandler;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Handler\XmlResponseHandler;
use Whoops\Run;

/**
 * Handle errors using the Whoops error handler for debugging.
 *
 * Proper status codes for all known error types are returned. In addition,
 * content negotiation is performed to return proper responses in various
 * environments such as HTML frontends or API backends.
 *
 * Should only be used in debug mode (because Whoops may expose sensitive data).
 */
class WhoopsFormatter implements HttpFormatter
{
    public function __construct(
        protected ViewFormatter $viewFormatter,
        protected string $sapi = PHP_SAPI
    ) {
    }

    public function format(HandledError $error, Request $request): Response
    {
        if (! $error->shouldBeReported()) {
            return $this->viewFormatter->format($error, $request);
        }

        $handler = $this->createHandler($request);

        $whoops = new Run();
        $whoops->allowQuit(false);
        $whoops->writeToOutput(false);
        $whoops->pushHandler($handler);

        return new TextResponse(
            $whoops->handleException($error->getException()),
            $error->getStatusCode(),
            ['Content-Type' => $handler->contentType()]
        );
    }

    protected function createHandler(Request $request): PrettyPageHandler|JsonResponseHandler|XmlResponseHandler|PlainTextHandler
    {
        return match ($this->negotiateContentType($request)) {
            'text/html', 'application/xhtml+xml' => $this->createHtmlHandler(),
            'application/json', 'text/json', 'application/x-json' => (new JsonResponseHandler())->addTraceToOutput(true),
            'application/xml', 'text/xml', 'application/x-xml' => (new XmlResponseHandler())->addTraceToOutput(true),
            default => new PlainTextHandler(),
        };
    }

    protected function negotiateContentType(Request $request): string
    {
        // On the command line this is mostly read in a test's failure message, and
        // `*/*` is what curl and most HTTP libraries send unless told otherwise.
        if ($this->sapi === 'cli' || $request->getHeaderLine('Accept') === '*/*') {
            return 'text/plain';
        }

        // XHTML is served as `text/html`, so it comes last for `application/*` to
        // match a type that is really sent.
        return RequestUtil::getPreferredContentType($request, [
            'text/html',
            'application/json', 'text/json', 'application/x-json',
            'application/xml', 'text/xml', 'application/x-xml',
            'text/plain',
            'application/xhtml+xml',
        ]);
    }

    protected function createHtmlHandler(): PrettyPageHandler
    {
        $handler = new PrettyPageHandler();
        // Whoops checks `PHP_SAPI` itself and would print nothing on `cli`, whatever `$sapi` says.
        $handler->handleUnconditionally(true);

        return $handler;
    }
}
