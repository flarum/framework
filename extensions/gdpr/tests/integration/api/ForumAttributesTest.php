<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ForumAttributesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extension('flarum-gdpr');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => 4],
            ],
        ]);
    }

    #[Test]
    public function erasure_methods_are_serialized_and_with_the_correct_type()
    {
        $response = $this->send(
            $this->request(
                'GET',
                '/api',
                [
                    'authenticatedAs' => null,
                ]
            )
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayHasKey('erasureAnonymizationAllowed', $json['data']['attributes']);
        $this->assertArrayHasKey('erasureDeletionAllowed', $json['data']['attributes']);

        $this->assertIsBool($json['data']['attributes']['erasureAnonymizationAllowed']);
        $this->assertIsBool($json['data']['attributes']['erasureDeletionAllowed']);

        $this->assertTrue($json['data']['attributes']['erasureAnonymizationAllowed']);
        $this->assertFalse($json['data']['attributes']['erasureDeletionAllowed']);
        $this->assertSame(ErasureRequest::MODE_ANONYMIZATION, $json['data']['attributes']['erasureDefaultMode']);
    }

    #[Test]
    public function normal_users_do_not_see_gdpr_data()
    {
        $response = $this->send(
            $this->request(
                'GET',
                '/api',
                [
                    'authenticatedAs' => 2,
                ]
            )
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('gdpr-data-types', $json['data']['attributes']);
        $this->assertFalse($json['data']['attributes']['canProcessErasureRequests']);
        $this->assertArrayNotHasKey('erasureRequestCount', $json['data']['attributes']);
    }

    #[Test]
    public function admins_see_gdpr_data()
    {
        $response = $this->send(
            $this->request(
                'GET',
                '/api',
                [
                    'authenticatedAs' => 1,
                ]
            )
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertTrue($json['data']['attributes']['canProcessErasureRequests']);
        $this->assertArrayHasKey('erasureRequestCount', $json['data']['attributes']);
    }

    #[Test]
    public function user_with_permission_can_see_gdpr_data()
    {
        $response = $this->send(
            $this->request(
                'GET',
                '/api',
                [
                    'authenticatedAs' => 3,
                ]
            )
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);

        $this->assertArrayNotHasKey('gdpr-data-types', $json['data']['attributes']);

        $this->assertTrue($json['data']['attributes']['canProcessErasureRequests']);
        $this->assertArrayHasKey('erasureRequestCount', $json['data']['attributes']);
    }

    #[Test]
    public function actor_erasure_request_is_included_in_forum_payload()
    {
        $this->prepareDatabase([
            ErasureRequest::class => [
                [
                    'id' => 1,
                    'user_id' => 2,
                    'status' => ErasureRequest::STATUS_PROCESSING,
                    'reason' => 'No longer using this forum.',
                    'created_at' => Carbon::now()->subDays(2),
                    'user_confirmed_at' => Carbon::now()->subDay(),
                    'processing_started_at' => Carbon::now(),
                ],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api', ['authenticatedAs' => 2])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);
        $included = $json['included'] ?? [];

        $actor = null;
        $erasure = null;
        foreach ($included as $item) {
            if (($item['type'] ?? null) === 'users' && ($item['id'] ?? null) === '2') {
                $actor = $item;
            }
            if (($item['type'] ?? null) === 'user-erasure-requests' && ($item['id'] ?? null) === '1') {
                $erasure = $item;
            }
        }

        $this->assertNotNull($actor);
        $this->assertEquals('1', $actor['relationships']['erasureRequest']['data']['id'] ?? null);
        $this->assertNotNull($erasure);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSING, $erasure['attributes']['status'] ?? null);
    }
}
