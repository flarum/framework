<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket;

use Flarum\Api\ApiKey;
use Flarum\Http\AccessToken;
use Flarum\Realtime\Websocket\Channel\Manager;

/**
 * Tokens expire, and tokens and API keys are deleted in bulk (garbage collection,
 * remember-me token swaps, GDPR erasure, extensions), without an event to
 * terminate their sockets on.
 */
class RevokedTokenSweep
{
    public function __construct(
        protected Manager $manager
    ) {
    }

    public function __invoke(): void
    {
        $this->check($this->manager->credentialsInUse());
    }

    public function checkNew(): void
    {
        $credentials = $this->manager->takeNewCredentials();

        try {
            $this->check($credentials);
        } catch (\Throwable $e) {
            $this->manager->recheckCredentials($credentials);

            throw $e;
        }
    }

    /**
     * @param string[] $credentials
     */
    protected function check(array $credentials): void
    {
        $ids = ['token' => [], 'apiKey' => []];

        foreach ($credentials as $credential) {
            [$type, $id] = explode(':', $credential, 2);
            $ids[$type][] = (int) $id;
        }

        $valid = [];

        foreach (array_chunk($ids['token'], 500) as $chunk) {
            // A replica that lags could miss a token just issued, or one just deleted.
            foreach (AccessToken::query()->useWritePdo()->whereIn('id', $chunk)->whereValid()->pluck('id') as $id) {
                $valid[] = "token:$id";
            }
        }

        foreach (array_chunk($ids['apiKey'], 500) as $chunk) {
            foreach (ApiKey::query()->useWritePdo()->whereIn('id', $chunk)->pluck('id') as $id) {
                $valid[] = "apiKey:$id";
            }
        }

        $this->manager->credentialsValid($valid);

        if ($revoked = array_diff($credentials, $valid)) {
            $this->manager->terminateCredentialConnections(array_values($revoked));
        }
    }
}
