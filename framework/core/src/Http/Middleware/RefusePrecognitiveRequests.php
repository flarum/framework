<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Middleware;

use Flarum\Api\Middleware\HandlePrecognitiveRequests;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Forum and admin routes can't validate without running, whatever API endpoint their name matches.
 */
class RefusePrecognitiveRequests extends HandlePrecognitiveRequests
{
    protected function supportsPrecognition(Request $request): bool
    {
        return false;
    }
}
