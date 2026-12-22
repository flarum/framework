<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

use OverflowException;
use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;

/**
 * Ratchet limits only the headers and whatever of the body arrives with them
 * together, which has to leave room for the body.
 */
class HttpRequestParser extends \Ratchet\Http\HttpRequestParser
{
    /**
     * In bytes. As much as nginx accepts by default.
     */
    protected const MAX_HEADERS_SIZE = 32 * 1024;

    /**
     * @param string $data
     */
    public function onMessage(ConnectionInterface $context, $data): ?RequestInterface
    {
        /** @phpstan-ignore-next-line */
        $received = ($context->httpBuffer ?? '').$data;
        // To Ratchet an end at the very start isn't one, so it keeps buffering.
        $headersSize = strpos($received, self::EOM) ?: strlen($received);

        if ($headersSize > static::MAX_HEADERS_SIZE) {
            throw new OverflowException('The request headers are too large.');
        }

        return parent::onMessage($context, $data);
    }
}
