<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Push;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Cache\Repository;
use Psr\Log\LoggerInterface;
use Pusher\ApiErrorException;
use Throwable;

/**
 * Remembers for a moment that the websocket server couldn't be reached, so that
 * requests don't each wait on it.
 */
class ServerReachability
{
    protected const KEY = 'flarum-realtime.unreachable';
    protected const SECONDS = 10;

    /** Trying again costs the full timeout, not a quick refusal. */
    protected const SECONDS_AFTER_TIMEOUT = 30;

    public function __construct(
        protected Repository $cache,
        protected LoggerInterface $logger
    ) {
    }

    public function isUnreachable(): bool
    {
        return $this->cache->has(static::KEY);
    }

    /**
     * @return bool whether the server couldn't be reached, rather than failing this one push
     */
    public function report(Throwable $e): bool
    {
        $connect = $this->connectException($e);
        $curlError = $connect?->getHandlerContext()['errno'] ?? null;
        $status = $e instanceof ApiErrorException ? $e->getCode() : null;

        // Before 7.3 the SDK drops the connection failure behind a POST, leaving status 0.
        // The others are a proxy's answer for a server that is down.
        $unreachable = $connect !== null || in_array($status, [0, 502, 503, 504], true);

        if ($unreachable) {
            $seconds = $curlError === CURLE_OPERATION_TIMEOUTED ? static::SECONDS_AFTER_TIMEOUT : static::SECONDS;
            $this->cache->put(static::KEY, true, $seconds);
        }

        // Never the message: it can hold the signed request URL, which could be replayed.
        $this->logger->warning(sprintf('[realtime] Could not push to the websocket server: %s.', match (true) {
            $curlError !== null => "cURL error $curlError",
            (bool) $status => "status $status",
            $unreachable => 'no connection',
            default => $e::class,
        }));

        return $unreachable;
    }

    /**
     * The SDK throws it as it is from a GET, and wraps it for a POST.
     */
    protected function connectException(Throwable $e): ?ConnectException
    {
        $previous = $e->getPrevious();

        return match (true) {
            $e instanceof ConnectException => $e,
            $previous instanceof ConnectException => $previous,
            default => null,
        };
    }
}
