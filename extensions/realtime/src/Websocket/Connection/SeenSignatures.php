<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Connection;

/**
 * Signed requests already accepted within the timestamp window, so a captured
 * one can't be sent again. Kept in memory: a request captured just before a
 * restart can be replayed once after it, within the window.
 */
class SeenSignatures
{
    /**
     * Seconds a signed request's timestamp may be from the server's clock, as on
     * Pusher's own servers: the forum and this server may run on different hosts.
     */
    public const WINDOW = 600;

    /** @var array<string, int> signature => its timestamp */
    private array $seen = [];

    private int $prunedAt = 0;

    public function firstUse(string $signature, int $timestamp): bool
    {
        $now = time();

        if ($now - $this->prunedAt >= 60) {
            $this->seen = array_filter($this->seen, fn (int $at): bool => abs($now - $at) <= self::WINDOW);
            $this->prunedAt = $now;
        }

        if (isset($this->seen[$signature])) {
            return false;
        }

        $this->seen[$signature] = $timestamp;

        return true;
    }
}
