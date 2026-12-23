<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Foundation\ErrorHandling;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\TextResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Whoops\Handler\PlainTextHandler;
use Whoops\Run;

/**
 * A formatter for places without the forum's views, like the installer.
 *
 * Unknown errors show the exception and its stack trace, but nothing about the
 * request or the server's environment. Traces reveal file paths, so don't use
 * this on an installed forum.
 */
class PlainTextFormatter implements HttpFormatter
{
    public function format(HandledError $error, Request $request): Response
    {
        $status = $error->getStatusCode();

        $text = $error->shouldBeReported()
            ? $this->describeException($error)
            : (new EmptyResponse($status))->getReasonPhrase();

        return new TextResponse($text, $status);
    }

    protected function describeException(HandledError $error): string
    {
        $whoops = new Run();
        $whoops->allowQuit(false);
        $whoops->writeToOutput(false);
        $whoops->pushHandler(new PlainTextHandler());

        return $whoops->handleException($error->getException());
    }
}
