<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * A download target that takes at most $limit bytes.
 *
 * The limit holds while the response is written, whatever the server says
 * about its length or leaves unsaid, and with cURL or PHP's own streams: both
 * stop the transfer when a write throws. What fitted is kept, so the planning
 * probe can read an archive's first bytes and stop there.
 */
final class CappedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /** @var StreamInterface */
    private $stream;

    private int $written = 0;

    public function __construct(StreamInterface $stream, private int $limit)
    {
        $this->stream = $stream;
    }

    public function write($string): int
    {
        $room = $this->limit - $this->written;

        if (strlen($string) > $room) {
            if ($room > 0) {
                $this->stream->write(substr($string, 0, $room));
            }

            $this->written = $this->limit;

            throw new CappedStreamFull();
        }

        $this->written += strlen($string);

        return $this->stream->write($string);
    }
}
