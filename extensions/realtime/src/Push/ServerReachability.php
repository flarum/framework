<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Push;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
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
     * Log a failed push, and pause if the server didn't answer at all.
     */
    public function report(Throwable $e): void
    {
        $transport = $this->transportFailure($e);

        if ($transport) {
            $this->cache->put(static::KEY, true, static::SECONDS);
        }

        // Never the message: it can hold the signed request URL, which could be replayed.
        $this->logger->warning(sprintf('[realtime] Could not push to the websocket server: %s.', match (true) {
            $transport !== null => 'no answer, cURL error '.($this->curlError($transport) ?? 'unknown'),
            $e instanceof ApiErrorException => 'it answered with status '.$e->getCode(),
            default => $e::class,
        }));
    }

    /**
     * The SDK throws the client's own exception from a GET, and wraps it for a POST.
     */
    protected function transportFailure(Throwable $e): ?TransferException
    {
        foreach ([$e, $e->getPrevious()] as $candidate) {
            if ($candidate instanceof TransferException) {
                return $candidate;
            }
        }

        return null;
    }

    protected function curlError(TransferException $e): ?int
    {
        return $e instanceof ConnectException || $e instanceof RequestException
            ? ($e->getHandlerContext()['errno'] ?? null)
            : null;
    }
}
