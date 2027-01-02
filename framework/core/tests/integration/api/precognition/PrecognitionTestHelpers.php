<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\precognition;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @mixin \Flarum\Testing\integration\TestCase
 */
trait PrecognitionTestHelpers
{
    protected function jsonRequest(string $method, string $path, ?int $as, ?array $json = null): ServerRequestInterface
    {
        return $this->request($method, $path, ['json' => $json, 'authenticatedAs' => $as])->withAttribute('bypassCsrfToken', true);
    }

    protected function precognitive(ServerRequestInterface $request): ServerRequestInterface
    {
        return $request->withHeader('Precognition', 'true');
    }

    protected function assertRefused(ResponseInterface $response): void
    {
        $this->assertEquals(400, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('precognition_not_supported', json_decode((string) $response->getBody(), true)['errors'][0]['code']);
        $this->assertEquals('true', $response->getHeaderLine('Precognition'));
    }
}
