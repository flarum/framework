<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extend;

use Flarum\Extension\Extension;
use Flarum\Http\Middleware\CheckForMaintenanceMode;
use Flarum\Http\Middleware\FrameAncestorsHeader;
use Flarum\Http\Middleware\HandleErrors;
use Flarum\Http\Middleware\ResolveRoute;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Log\LoggerInterface;

class Middleware implements ExtenderInterface
{
    private array $addMiddlewares = [];
    private array $removeMiddlewares = [];
    private array $replaceMiddlewares = [];
    private array $insertBeforeMiddlewares = [];
    private array $insertAfterMiddlewares = [];

    /**
     * @param string $frontend: The name of the frontend.
     */
    public function __construct(
        private readonly string $frontend
    ) {
    }

    /**
     * Adds a new middleware to the frontend.
     *
     * @param class-string<MiddlewareInterface> $middleware: ::class attribute of the middleware class.
     *                            Must implement \Psr\Http\Server\MiddlewareInterface.
     */
    public function add(string $middleware): self
    {
        $this->addMiddlewares[] = $middleware;

        return $this;
    }

    /**
     * Replaces an existing middleware of the frontend.
     *
     * @param class-string<MiddlewareInterface> $originalMiddleware: ::class attribute of the original middleware class.
     *                                    Or container binding name.
     * @param class-string<MiddlewareInterface> $newMiddleware: ::class attribute of the middleware class.
     *                            Must implement \Psr\Http\Server\MiddlewareInterface.
     */
    public function replace(string $originalMiddleware, string $newMiddleware): self
    {
        $this->replaceMiddlewares[$originalMiddleware] = $newMiddleware;

        return $this;
    }

    /**
     * Removes a middleware from the frontend.
     *
     * @param class-string<MiddlewareInterface> $middleware: ::class attribute of the middleware class.
     *                                    Or container binding name.
     */
    public function remove(string $middleware): self
    {
        $this->removeMiddlewares[] = $middleware;

        return $this;
    }

    /**
     * Inserts a middleware before an existing middleware.
     *
     * If the original middleware was replaced, its replacement is used. If neither is
     * in the stack, a warning is logged and the first middleware is used instead; to
     * skip the insertion in that case, use {@see insertBeforeIfPresent()}.
     *
     * @param class-string<MiddlewareInterface> $originalMiddleware: ::class attribute of the original middleware class.
     *                                    Or container binding name.
     * @param class-string<MiddlewareInterface> $newMiddleware: ::class attribute of the middleware class.
     *                            Must implement \Psr\Http\Server\MiddlewareInterface.
     */
    public function insertBefore(string $originalMiddleware, string $newMiddleware): self
    {
        $this->insertBeforeMiddlewares[$originalMiddleware] = [$newMiddleware, false];

        return $this;
    }

    /**
     * Inserts a middleware after an existing middleware.
     *
     * A replaced or missing original middleware is handled as in {@see insertBefore()};
     * to skip the insertion when it is missing, use {@see insertAfterIfPresent()}.
     *
     * @param class-string<MiddlewareInterface> $originalMiddleware: ::class attribute of the original middleware class.
     *                                    Or container binding name.
     * @param class-string<MiddlewareInterface> $newMiddleware: ::class attribute of the middleware class.
     *                            Must implement \Psr\Http\Server\MiddlewareInterface.
     */
    public function insertAfter(string $originalMiddleware, string $newMiddleware): self
    {
        $this->insertAfterMiddlewares[$originalMiddleware] = [$newMiddleware, false];

        return $this;
    }

    /**
     * Like {@see insertBefore()}, but skips the insertion if neither the original
     * middleware nor its replacement is in the stack, for example because the
     * extension that adds it is disabled.
     *
     * @param class-string<MiddlewareInterface> $originalMiddleware: ::class attribute of the original middleware class.
     *                                    Or container binding name.
     * @param class-string<MiddlewareInterface> $newMiddleware: ::class attribute of the middleware class.
     *                            Must implement \Psr\Http\Server\MiddlewareInterface.
     */
    public function insertBeforeIfPresent(string $originalMiddleware, string $newMiddleware): self
    {
        $this->insertBeforeMiddlewares[$originalMiddleware] = [$newMiddleware, true];

        return $this;
    }

    /**
     * Like {@see insertAfter()}, but skips the insertion if neither the original
     * middleware nor its replacement is in the stack.
     *
     * @param class-string<MiddlewareInterface> $originalMiddleware: ::class attribute of the original middleware class.
     *                                    Or container binding name.
     * @param class-string<MiddlewareInterface> $newMiddleware: ::class attribute of the middleware class.
     *                            Must implement \Psr\Http\Server\MiddlewareInterface.
     */
    public function insertAfterIfPresent(string $originalMiddleware, string $newMiddleware): self
    {
        $this->insertAfterMiddlewares[$originalMiddleware] = [$newMiddleware, true];

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend("flarum.$this->frontend.middleware", function ($existingMiddleware) use ($container): array {
            // remove() leaves gaps in the keys, and the insertions below use keys as offsets.
            $existingMiddleware = array_values($existingMiddleware);

            foreach ($this->addMiddlewares as $addMiddleware) {
                $existingMiddleware[] = $addMiddleware;
            }

            $replacements = $this->replacements($container);

            foreach ($this->replaceMiddlewares as $originalMiddleware => $newMiddleware) {
                $originalMiddleware = $this->nameInStack($originalMiddleware, $existingMiddleware);
                $positions = array_keys($existingMiddleware, $originalMiddleware, true);

                // Replacing an absent middleware must not overwrite an earlier replacement of it.
                if ($positions) {
                    $existingMiddleware = array_replace($existingMiddleware, array_fill_keys($positions, $newMiddleware));
                    $replacements[$originalMiddleware] = $newMiddleware;
                }
            }

            $container->instance("flarum.$this->frontend.middleware.replacements", $replacements);

            foreach ($this->insertBeforeMiddlewares as $originalMiddleware => [$newMiddleware, $optional]) {
                $offset = $this->offsetOf($originalMiddleware, $newMiddleware, $optional, $existingMiddleware, $replacements, $container);

                if ($offset !== null) {
                    array_splice($existingMiddleware, $offset, 0, $newMiddleware);
                }
            }

            foreach ($this->insertAfterMiddlewares as $originalMiddleware => [$newMiddleware, $optional]) {
                $offset = $this->offsetOf($originalMiddleware, $newMiddleware, $optional, $existingMiddleware, $replacements, $container);

                if ($offset !== null) {
                    array_splice($existingMiddleware, $offset + 1, 0, $newMiddleware);
                }
            }

            return array_diff($existingMiddleware, array_map(
                fn (string $middleware): string => $this->nameInStack($middleware, $existingMiddleware),
                $this->removeMiddlewares
            ));
        });
    }

    /**
     * The replacements made by earlier extenders, whose originals are gone from the stack.
     *
     * @return array<string, string>
     */
    private function replacements(Container $container): array
    {
        $key = "flarum.$this->frontend.middleware.replacements";

        return $container->bound($key) ? $container->make($key) : [];
    }

    /**
     * Core middleware that the stacks list by container binding, not by class name.
     *
     * @return array<class-string<MiddlewareInterface>, string>
     */
    private function bindingNames(): array
    {
        return [
            HandleErrors::class => "flarum.$this->frontend.error_handler",
            ResolveRoute::class => "flarum.$this->frontend.route_resolver",
            CheckForMaintenanceMode::class => "flarum.$this->frontend.check_for_maintenance",
            FrameAncestorsHeader::class => "flarum.$this->frontend.frame_ancestors",
        ];
    }

    /**
     * The name the stack lists a middleware under: its own, that of its container binding or
     * that of its replacement. A middleware that is missing gets a name that is not in the stack.
     *
     * @param array<string> $existingMiddleware
     * @param array<string, string> $replacements
     */
    private function nameInStack(string $middleware, array $existingMiddleware, array $replacements = []): string
    {
        $otherNames = $replacements + $this->bindingNames();
        $seen = [];

        while (! in_array($middleware, $existingMiddleware, true) && isset($otherNames[$middleware]) && ! isset($seen[$middleware])) {
            $seen[$middleware] = true;
            $middleware = $otherNames[$middleware];
        }

        return $middleware;
    }

    /**
     * @param array<string> $existingMiddleware
     * @param array<string, string> $replacements
     */
    private function offsetOf(string $originalMiddleware, string $newMiddleware, bool $optional, array $existingMiddleware, array $replacements, Container $container): ?int
    {
        $offset = array_search($this->nameInStack($originalMiddleware, $existingMiddleware, $replacements), $existingMiddleware, true);

        if ($offset !== false) {
            return $offset;
        }

        $message = "Cannot insert middleware [$newMiddleware] relative to [$originalMiddleware]:"
            ." it is not present in the [$this->frontend] middleware stack.";

        $logger = $container->make(LoggerInterface::class);

        if ($optional) {
            $logger->debug($message.' The insertion was skipped.');

            return null;
        }

        $logger->warning($message
            .' Another extension may have removed it, or it was never registered.'
            .' It was inserted relative to the first middleware instead; use insertBeforeIfPresent() or'
            .' insertAfterIfPresent() to skip the insertion.');

        return 0;
    }
}
