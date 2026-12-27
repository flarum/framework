<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\precognition;

use Carbon\Carbon;
use Flarum\Api\ApiKey;
use Flarum\Api\PrecognitionThrottler;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\Test;

class PrecognitionLimiterTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);

        PrecognitionThrottler::$maxAttempts = 1;
    }

    /**
     * Sends invalid input: 422 while the limit allows it, 429 after.
     */
    protected function attempt(string $ip, ?int $as = null, array $headers = ['Precognition' => 'true']): int
    {
        $request = $this->requestWithJsonBody(
            new ServerRequest(['REMOTE_ADDR' => $ip], [], '/api/users', 'POST', headers: $headers),
            ['data' => ['attributes' => ['username' => 'bad name!']]]
        )->withAttribute('bypassCsrfToken', true);

        $response = $this->send($as ? $this->requestAsUser($request, $as) : $request);

        $this->assertEquals($headers['Precognition'] ?? '', $response->getHeaderLine('Precognition'));

        return $response->getStatusCode();
    }

    #[Test]
    public function guests_are_limited_per_ip_whatever_the_headers_say()
    {
        $this->assertEquals(422, $this->attempt('10.0.0.1'));
        $this->assertEquals(429, $this->attempt('10.0.0.1', headers: [
            'Precognition' => 'true',
            'X-Forwarded-For' => '1.2.3.4',
            'X-Real-IP' => '1.2.3.4',
            'Forwarded' => 'for=1.2.3.4',
            'Client-IP' => '1.2.3.4',
        ]));
        $this->assertEquals(422, $this->attempt('10.0.0.2'));
    }

    #[Test]
    public function users_are_limited_per_user_and_can_still_write()
    {
        $this->assertEquals(422, $this->attempt('10.0.0.1', 1));
        $this->assertEquals(429, $this->attempt('10.0.0.2', 1));
        $this->assertEquals(422, $this->attempt('10.0.0.1', 2));
        $this->assertEquals(422, $this->attempt('10.0.0.1', 1, headers: []));
    }

    #[Test]
    public function requests_with_an_api_key_are_not_limited()
    {
        $this->prepareDatabase([
            ApiKey::class => [
                ['key' => 'secret', 'user_id' => 1, 'created_at' => Carbon::now()],
            ],
        ]);

        $headers = ['Precognition' => 'true', 'Authorization' => 'Token secret'];

        $this->assertEquals(422, $this->attempt('10.0.0.1', headers: $headers));
        $this->assertEquals(422, $this->attempt('10.0.0.1', headers: $headers));
    }

    #[Test]
    public function a_limiter_bound_after_the_first_request_is_used()
    {
        $this->assertEquals(422, $this->attempt('10.0.0.1'));

        $this->app()->getContainer()->instance('flarum.api.precognition_throttler', fn (): bool => true);

        $this->assertEquals(429, $this->attempt('10.0.0.2'));
    }

    #[Test]
    public function a_counter_expiring_mid_request_still_expires()
    {
        PrecognitionThrottler::$decaySeconds = 30;

        $store = new ExpiresBeforeIncrementStore();

        $this->app()->getContainer()->instance('flarum.api.precognition_throttler', new PrecognitionThrottler(new RateLimiter(new Repository($store))));

        $this->assertEquals(422, $this->attempt('10.0.0.1'));

        $store->expireBeforeNextIncrement = true;
        $this->assertEquals(422, $this->attempt('10.0.0.1'));
        $this->assertEquals(429, $this->attempt('10.0.0.1'));

        Carbon::setTestNow(Carbon::now()->addSeconds(PrecognitionThrottler::$decaySeconds + 1));

        $this->assertEquals(422, $this->attempt('10.0.0.1'));
    }
}

/**
 * Lets an existing counter expire between the limiter's add() and increment().
 */
class ExpiresBeforeIncrementStore extends ArrayStore
{
    public bool $expireBeforeNextIncrement = false;

    public function increment($key, $value = 1)
    {
        if ($this->expireBeforeNextIncrement) {
            $this->expireBeforeNextIncrement = false;
            $this->forget($key);
        }

        return parent::increment($key, $value);
    }
}
