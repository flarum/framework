<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http;

use Flarum\Database\ConnectionFailure;
use Flarum\Foundation\ErrorHandling\LogReporter;
use Flarum\Foundation\SiteInterface;
use Illuminate\Contracts\Container\Container;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\HttpHandlerRunner\RequestHandlerRunner;
use Laminas\Stratigility\Middleware\ErrorResponseGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

readonly class Server
{
    private const string UNAVAILABLE_MESSAGE = 'This forum is temporarily unavailable. Please try again in a moment.';

    public function __construct(
        private SiteInterface $site
    ) {
    }

    public function listen(): void
    {
        $runner = new RequestHandlerRunner(
            $this->safelyBootAndGetHandler(),
            new Emitter,
            [ServerRequestFactory::class, 'fromGlobals'],
            function (Throwable $e) {
                $generator = new ErrorResponseGenerator;

                return $generator($e, new ServerRequest, new Response);
            }
        );

        $runner->run();
    }

    /**
     * Try to boot Flarum, and retrieve the app's HTTP request handler.
     *
     * We catch all exceptions happening during this process and format them to
     * prevent exposure of sensitive information.
     *
     * @throws Throwable
     */
    private function safelyBootAndGetHandler() // @phpstan-ignore-line
    {
        try {
            return $this->site->bootApp()->getRequestHandler();
        } catch (Throwable $e) {
            // A database that refuses connections for now (e.g. max_user_connections reached)
            // gets a 503, so crawlers, CDNs and monitors treat it as temporary.
            $unavailable = ConnectionFailure::isTemporary($e);

            // Apply response code first so whatever happens, it's set before anything is printed
            http_response_code($unavailable ? 503 : 500);

            if ($unavailable) {
                header('Retry-After: 60');
            }

            try {
                $this->cleanBootExceptionLog($e, $unavailable);
            } catch (Throwable) {
                // Ignore errors in logger. The important goal is to log the original error
            }

            $this->fallbackBootExceptionLog($e, $unavailable);
        }
    }

    /**
     * Attempt to log the boot exception in a clean way and stop the script execution.
     * This means looking for debug mode and/or our normal error logger.
     * There is always a risk for this to fail,
     * for example if the container bindings aren't present
     * or if there is a filesystem error.
     * @throws Throwable
     */
    private function cleanBootExceptionLog(Throwable $error, bool $unavailable): void
    {
        $container = resolve(Container::class);

        if ($container->has('flarum.config') && resolve('flarum.config')->inDebugMode()) {
            // If the application booted far enough for the config to be available, we will check for debug mode
            // Since the config is loaded very early, it is very likely to be available from the container
            $message = $error->getMessage();
            $file = $error->getFile();
            $line = $error->getLine();
            $type = $error::class;

            echo <<<ERROR
            Flarum encountered a boot error ($type)<br />
            <b>$message</b><br />
            thrown in <b>$file</b> on line <b>$line</b>

<pre>$error</pre>
ERROR;
            exit(1);
        }

        if ($container->has(LoggerInterface::class)) {
            // If the application booted far enough for the logger to be available, we will log the error there
            // Considering most boot errors are related to database or extensions, the logger should already be loaded
            // We check for LoggerInterface binding because it's a constructor dependency of LogReporter,
            // then instantiate LogReporter through the container for automatic dependency injection
            resolve(LogReporter::class)->report($error);

            echo $unavailable
                ? self::UNAVAILABLE_MESSAGE
                : 'Flarum encountered a boot error. Details have been logged to the Flarum log file.';
            exit(1);
        }
    }

    /**
     * If the clean logging doesn't work, then we have a last opportunity.
     * Here we need to be extra careful not to include anything that might be sensitive on the page.
     *
     * @throws Throwable
     */
    private function fallbackBootExceptionLog(Throwable $error, bool $unavailable): void
    {
        echo $unavailable
            ? self::UNAVAILABLE_MESSAGE.'<br />'
            : 'Flarum encountered a boot error. Details have been logged to the system PHP log file.<br />';

        // Throwing the exception ensures it will be visible with PHP display_errors=On
        // but invisible if that feature is turned off
        // PHP will also automatically choose a valid place to log it based on the system settings
        throw $error;
    }
}
