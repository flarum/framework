<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use React\Stream\WritableStreamInterface;
use SplQueue;

/**
 * Limits what a client leaves unread: React keeps everything written to a
 * connection in memory until the client reads it, however much that becomes.
 */
class ClientConnection implements ConnectionInterface
{
    /**
     * What React buffers before it reports a connection as full.
     */
    protected const CHUNK_SIZE = 64 * 1024;

    /**
     * Ratchet identifies a connection by it.
     *
     * @var resource
     */
    public $stream;

    /**
     * Passed on chunk by chunk, which shows whether the client is reading.
     *
     * @var SplQueue<string>
     */
    protected SplQueue $queue;

    /**
     * This client's part of the backlog.
     */
    protected int $unread = 0;

    protected bool $full = false;
    protected bool $ending = false;
    protected ?TimerInterface $timer = null;

    /**
     * @param float $timeout seconds a client may go without reading anything it was sent
     */
    public function __construct(
        protected ConnectionInterface $connection,
        protected Backlog $backlog,
        protected float $timeout = 30
    ) {
        /** @phpstan-ignore-next-line React's connections have it, their interface doesn't. */
        $this->stream = $connection->stream;
        $this->queue = new SplQueue();

        $connection->on('drain', $this->drained(...));
        $connection->on('close', $this->closed(...));
    }

    public function write($data): bool
    {
        if ($this->ending) {
            return false;
        }

        // Only a client that is already behind: one that keeps up gets a message of any size.
        if ($this->full && $this->backlog->bytes + strlen($data) > $this->backlog->max) {
            $this->closed();

            // Not from within the broadcast this may be part of.
            Loop::futureTick($this->close(...));

            return false;
        }

        foreach (str_split($data, static::CHUNK_SIZE) as $chunk) {
            $this->queue->enqueue($chunk);
            $this->count(strlen($chunk));
        }

        $this->flush();

        return ! $this->full;
    }

    public function end($data = null): void
    {
        if ($this->ending) {
            return;
        }

        if ($data !== null) {
            $this->write($data);
        }

        $this->ending = true;
        $this->connection->pause();
        $this->flush();

        if ($this->timer === null && is_resource($this->stream)) {
            $this->restartTimer();
        }
    }

    public function close(): void
    {
        $this->connection->close();
    }

    protected function flush(): void
    {
        while (! $this->full && ! $this->queue->isEmpty()) {
            $chunk = $this->queue->dequeue();
            $this->count(-strlen($chunk));

            if (! $this->connection->write($chunk)) {
                $this->full = true;
                $this->count(static::CHUNK_SIZE);
                $this->restartTimer();

                // What it sends meanwhile could only add more replies to the pile.
                $this->connection->pause();
            }
        }

        if ($this->ending && $this->queue->isEmpty()) {
            $this->connection->end();
        }
    }

    protected function drained(): void
    {
        if (! $this->full) {
            return;
        }

        $this->full = false;
        $this->count(-static::CHUNK_SIZE);

        if ($this->ending) {
            $this->restartTimer();
        } else {
            $this->stopTimer();
        }

        $this->flush();

        if (! $this->full && ! $this->ending) {
            $this->connection->resume();
        }
    }

    protected function closed(): void
    {
        $this->ending = true;
        $this->full = false;
        $this->queue = new SplQueue();
        $this->count(-$this->unread);
        $this->stopTimer();
    }

    protected function count(int $bytes): void
    {
        $this->unread += $bytes;
        $this->backlog->bytes += $bytes;
    }

    protected function restartTimer(): void
    {
        $this->stopTimer();
        $this->timer = Loop::addTimer($this->timeout, $this->close(...));
    }

    protected function stopTimer(): void
    {
        if ($this->timer) {
            Loop::cancelTimer($this->timer);
            $this->timer = null;
        }
    }

    public function isReadable(): bool
    {
        return $this->connection->isReadable();
    }

    public function isWritable(): bool
    {
        return ! $this->ending && $this->connection->isWritable();
    }

    public function pause(): void
    {
        $this->connection->pause();
    }

    public function resume(): void
    {
        $this->connection->resume();
    }

    public function pipe(WritableStreamInterface $dest, array $options = []): WritableStreamInterface
    {
        return $this->connection->pipe($dest, $options);
    }

    public function getRemoteAddress(): ?string
    {
        return $this->connection->getRemoteAddress();
    }

    public function getLocalAddress(): ?string
    {
        return $this->connection->getLocalAddress();
    }

    /** @param string $event */
    public function on($event, callable $listener): static
    {
        $this->connection->on($event, $listener);

        return $this;
    }

    /** @param string $event */
    public function once($event, callable $listener): static
    {
        $this->connection->once($event, $listener);

        return $this;
    }

    /** @param string $event */
    public function removeListener($event, callable $listener): void
    {
        $this->connection->removeListener($event, $listener);
    }

    /** @param string|null $event */
    public function removeAllListeners($event = null): void
    {
        $this->connection->removeAllListeners($event);
    }

    /** @param string|null $event */
    public function listeners($event = null): array
    {
        return $this->connection->listeners($event);
    }

    /** @param string $event */
    public function emit($event, array $arguments = []): void
    {
        $this->connection->emit($event, $arguments);
    }
}
