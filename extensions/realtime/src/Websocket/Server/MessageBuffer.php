<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

use Closure;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;

class MessageBuffer extends \Ratchet\RFC6455\Messaging\MessageBuffer
{
    /**
     * @param Closure $onTooManyFragments called for every fragment too many
     * @param int $maxMessageSize in bytes
     */
    public function __construct(
        CloseFrameChecker $frameChecker,
        Closure $onMessage,
        Closure $onControl,
        protected Closure $onTooManyFragments,
        int $maxMessageSize
    ) {
        parent::__construct($frameChecker, $onMessage, $onControl, true, null, $maxMessageSize, $maxMessageSize);
    }

    public function newMessage(): Message
    {
        return new Message($this->onTooManyFragments);
    }
}
