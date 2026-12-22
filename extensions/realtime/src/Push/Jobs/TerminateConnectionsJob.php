<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Push\Jobs;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Queue\Jobs\SyncJob;
use Psr\Log\LoggerInterface;
use Pusher\PusherException;
use RuntimeException;

class TerminateConnectionsJob extends Job
{
    public const INLINE_CLIENT = 'flarum-realtime.pusher.inline';

    /**
     * Until it runs, a revoked session's sockets keep receiving pushes, until the
     * next sweep if their tokens are gone (every 30 seconds, see RevokedTokenSweep).
     */
    public int $tries = 5;

    /** @var int[] */
    public array $backoff = [5, 15, 30, 60];

    /**
     * @param 'users'|'tokens'|'api_keys' $subject
     */
    private function __construct(
        private string $subject,
        private int $id
    ) {
        parent::__construct();
    }

    public static function forUser(int $userId): self
    {
        return new self('users', $userId);
    }

    public static function forToken(int $tokenId): self
    {
        return new self('tokens', $tokenId);
    }

    public static function forApiKey(int $apiKeyId): self
    {
        return new self('api_keys', $apiKeyId);
    }

    /**
     * Contains its own failures, and must be attempted even while pushes are skipped.
     */
    public function middleware(): array
    {
        return [];
    }

    public function __invoke(LoggerInterface $logger): void
    {
        // On the sync queue this runs inside the request, logging out for one: one
        // short attempt, since the sweep catches what it misses.
        $pusher = $this->job === null || $this->job instanceof SyncJob ? resolve(self::INLINE_CLIENT) : $this->pusher();

        try {
            // Without a nonce, two calls for the same id in the same second would be
            // signed identically, and the second ignored as a replay.
            $pusher->post(
                "/$this->subject/$this->id/terminate_connections",
                json_encode(['nonce' => bin2hex(random_bytes(8))])
            );
        } catch (PusherException|GuzzleException $e) {
            // The message can hold the signed request URL, which could be replayed.
            $failure = sprintf('Could not terminate the websocket connections of %s %d (%s).', str_replace('_', ' ', rtrim($this->subject, 's')), $this->id, $e::class);
            $logger->warning($failure);

            // On the sync queue this runs inside the logout request, which must
            // not fail; a worker retries instead.
            if ($this->job !== null && ! $this->job instanceof SyncJob) {
                throw new RuntimeException($failure);
            }
        }
    }
}
