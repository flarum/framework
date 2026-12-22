<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

use Closure;
use Ratchet\RFC6455\Messaging\FrameInterface;

/**
 * Every fragment is kept until the last one arrives, and takes far more memory
 * than its payload, down to an empty one, which Ratchet's size limit ignores.
 */
class Message extends \Ratchet\RFC6455\Messaging\Message
{
    public const MAX_FRAGMENTS = 128;

    public function __construct(protected Closure $onTooManyFragments)
    {
        parent::__construct();
    }

    public function addFrame(FrameInterface $fragment): static
    {
        if ($this->count() < self::MAX_FRAGMENTS) {
            parent::addFrame($fragment);
        } else {
            ($this->onTooManyFragments)();
        }

        return $this;
    }
}
