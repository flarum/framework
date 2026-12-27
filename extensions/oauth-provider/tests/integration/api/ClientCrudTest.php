<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Tests\integration\api;

use Carbon\Carbon;
use Flarum\OAuthProvider\Models\Client;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ClientCrudTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const string URL_ID = 'https://app.example.com/oauth/client.json';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-oauth-provider');

        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            'oauth_provider_clients' => [
                [
                    'id' => 'existing-client',
                    'name' => 'Existing',
                    'secret' => null,
                    'redirect_uris' => json_encode(['https://example.com/cb']),
                    'scopes' => null,
                    'confidential' => 1,
                    'revoked' => 0,
                    'created_at' => $now,
                ],
                [
                    'id' => 'client-to-update',
                    'name' => 'Old Name',
                    'secret' => null,
                    'redirect_uris' => json_encode(['https://example.com/cb']),
                    'scopes' => null,
                    'confidential' => 1,
                    'revoked' => 0,
                    'created_at' => $now,
                ],
                [
                    'id' => 'client-to-rotate',
                    'name' => 'Rotate Me',
                    'secret' => hash('sha256', 'original-secret'),
                    'redirect_uris' => json_encode(['https://example.com/cb']),
                    'scopes' => null,
                    'confidential' => 1,
                    'revoked' => 0,
                    'created_at' => $now,
                ],
                [
                    'id' => 'public-client',
                    'name' => 'Public',
                    'secret' => null,
                    'redirect_uris' => json_encode(['https://example.com/cb']),
                    'scopes' => null,
                    'confidential' => 0,
                    'revoked' => 0,
                    'created_at' => $now,
                ],
                [
                    'id' => 'protected-client',
                    'name' => 'Protected',
                    'secret' => hash('sha256', 'x'),
                    'redirect_uris' => json_encode(['https://example.com/cb']),
                    'scopes' => null,
                    'confidential' => 1,
                    'revoked' => 0,
                    'created_at' => $now,
                ],
                [
                    'id' => self::URL_ID,
                    'name' => 'Metadata document',
                    'secret' => null,
                    'redirect_uris' => json_encode(['https://app.example.com/cb']),
                    'scopes' => null,
                    'confidential' => 0,
                    'revoked' => 0,
                    'source' => Client::SOURCE_METADATA_DOCUMENT,
                    'created_at' => $now,
                ],
                [
                    'id' => 'client-to-delete',
                    'name' => 'Delete Me',
                    'secret' => null,
                    'redirect_uris' => json_encode(['https://example.com/cb']),
                    'scopes' => null,
                    'confidential' => 1,
                    'revoked' => 0,
                    'created_at' => $now,
                ],
            ],
        ]);
    }

    #[Test]
    public function guest_cannot_list_clients(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/oauth-provider-clients')
                ->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(401, $response->getStatusCode());
    }

    #[Test]
    public function normal_user_cannot_list_clients(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/oauth-provider-clients', ['authenticatedAs' => 2])
                ->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function admin_can_list_clients(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/oauth-provider-clients', ['authenticatedAs' => 1])
                ->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);
        $this->assertGreaterThanOrEqual(1, count($body['data']));

        $names = array_map(fn (array $row) => $row['attributes']['name'], $body['data']);
        $this->assertContains('Existing', $names);
    }

    #[Test]
    public function a_requested_page_of_clients_links_to_the_rest(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/oauth-provider-clients', ['authenticatedAs' => 1])
                ->withQueryParams(['page' => ['limit' => '2']])
                ->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);

        $this->assertCount(2, $body['data']);
        $this->assertStringContainsString('page%5Boffset%5D=2', $body['links']['next'] ?? '');
    }

    #[Test]
    public function admin_can_create_confidential_client_and_receives_plain_secret(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/oauth-provider-clients', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'oauth-provider-clients',
                        'attributes' => [
                            'name' => 'Test App',
                            'redirectUris' => ['https://testapp.example.com/callback'],
                            'scopes' => ['openid', 'profile'],
                            'confidential' => true,
                        ],
                    ],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);

        $this->assertNotEmpty($body['data']['id']);
        $this->assertEquals('Test App', $body['data']['attributes']['name']);
        $this->assertTrue($body['data']['attributes']['confidential']);
        $this->assertIsString($body['data']['attributes']['plainSecret']);
        $this->assertNotEmpty($body['data']['attributes']['plainSecret']);

        /** @var Client $client */
        $client = Client::query()->find($body['data']['id']);
        $this->assertNotNull($client);

        // Secret stored on the model is a sha256 hash of the plain secret we returned.
        $this->assertEquals(
            hash('sha256', $body['data']['attributes']['plainSecret']),
            $client->secret
        );
    }

    #[Test]
    public function public_client_has_no_secret(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/oauth-provider-clients', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'oauth-provider-clients',
                        'attributes' => [
                            'name' => 'Public App',
                            'redirectUris' => ['https://spa.example.com/callback'],
                            'confidential' => false,
                        ],
                    ],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);

        $this->assertFalse($body['data']['attributes']['confidential']);
        $this->assertNull($body['data']['attributes']['plainSecret']);

        /** @var Client $client */
        $client = Client::query()->find($body['data']['id']);
        $this->assertNull($client->secret);
    }

    #[Test]
    public function admin_can_update_client(): void
    {
        $response = $this->send(
            $this->request('PATCH', '/api/oauth-provider-clients/client-to-update', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'oauth-provider-clients',
                        'id' => 'client-to-update',
                        'attributes' => [
                            'name' => 'New Name',
                            'revoked' => true,
                        ],
                    ],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());

        /** @var Client $client */
        $client = Client::query()->find('client-to-update');
        $this->assertEquals('New Name', $client->name);
        $this->assertTrue($client->revoked);
    }

    public static function blankNames(): array
    {
        return [
            'empty string' => [''],
            'whitespace' => ['   '],
        ];
    }

    #[Test]
    #[DataProvider('blankNames')]
    public function admin_cannot_update_a_client_to_a_blank_name(string $name): void
    {
        $response = $this->updateClient('client-to-update', ['name' => $name]);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('Old Name', Client::query()->find('client-to-update')->name);
    }

    #[Test]
    public function admin_can_rotate_client_secret(): void
    {
        $oldHash = hash('sha256', 'original-secret');

        $response = $this->send(
            $this->request('POST', '/api/oauth-provider-clients/client-to-rotate/rotate-secret', [
                'authenticatedAs' => 1,
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode());
        $body = json_decode($response->getBody()->getContents(), true);

        $this->assertIsString($body['data']['attributes']['plainSecret']);
        $this->assertNotEmpty($body['data']['attributes']['plainSecret']);

        /** @var Client $client */
        $client = Client::query()->find('client-to-rotate');
        $this->assertNotEquals($oldHash, $client->secret);
        $this->assertEquals(
            hash('sha256', $body['data']['attributes']['plainSecret']),
            $client->secret
        );
    }

    #[Test]
    public function rotate_rejects_public_clients(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/oauth-provider-clients/public-client/rotate-secret', [
                'authenticatedAs' => 1,
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function normal_user_cannot_rotate_client_secret(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/oauth-provider-clients/protected-client/rotate-secret', [
                'authenticatedAs' => 2,
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(403, $response->getStatusCode());
    }

    #[Test]
    public function admin_can_delete_client(): void
    {
        $response = $this->send(
            $this->request('DELETE', '/api/oauth-provider-clients/client-to-delete', ['authenticatedAs' => 1])
                ->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertNull(Client::query()->find('client-to-delete'));
    }

    #[Test]
    public function admin_can_update_and_delete_a_client_by_its_encoded_url_id(): void
    {
        $path = '/api/oauth-provider-clients/'.rawurlencode(self::URL_ID);

        $response = $this->send(
            $this->request('PATCH', $path, [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'oauth-provider-clients', 'id' => self::URL_ID, 'attributes' => ['revoked' => true]]],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue((bool) Client::query()->find(self::URL_ID)?->revoked);

        $response = $this->send(
            $this->request('DELETE', $path, ['authenticatedAs' => 1])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertNull(Client::query()->find(self::URL_ID));
        $this->assertNotNull(Client::query()->find('client-to-delete'));
    }

    #[Test]
    public function admin_cannot_set_an_empty_allowed_scope_list(): void
    {
        $response = $this->updateClient('client-to-update', ['scopes' => []]);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertStringContainsString('revoke', $response->getBody()->getContents());
        $this->assertNull(Client::query()->find('client-to-update')->scopes);
    }

    #[Test]
    public function admin_cannot_set_an_unregistered_scope(): void
    {
        $response = $this->updateClient('client-to-update', ['scopes' => ['openid', 'not-a-scope']]);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertStringContainsString('not-a-scope', $response->getBody()->getContents());
        $this->assertNull(Client::query()->find('client-to-update')->scopes);
    }

    #[Test]
    public function admin_cannot_set_a_non_string_scope(): void
    {
        $response = $this->updateClient('client-to-update', ['scopes' => ['openid', ['nested']]]);

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function admin_can_set_and_clear_registered_scopes(): void
    {
        $response = $this->updateClient('client-to-update', ['scopes' => ['openid', 'profile']]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['openid', 'profile'], Client::query()->find('client-to-update')->scopes);

        $response = $this->updateClient('client-to-update', ['scopes' => null]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertNull(Client::query()->find('client-to-update')->scopes);
    }

    #[Test]
    public function admin_cannot_create_a_client_with_an_empty_allowed_scope_list(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/oauth-provider-clients', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'oauth-provider-clients',
                        'attributes' => [
                            'name' => 'No Scopes',
                            'redirectUris' => ['https://app.example.com/callback'],
                            'scopes' => [],
                        ],
                    ],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertNull(Client::query()->where('name', 'No Scopes')->first());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidRedirectUris(): array
    {
        return [
            'empty list' => [[]],
            'not a list of strings' => [[['https://app.example.com/cb']]],
            'javascript scheme' => [['javascript:alert(1)']],
            'relative' => [['/callback']],
            'fragment' => [['https://app.example.com/cb#frag']],
            'plain http on a public host' => [['http://app.example.com/cb']],
            'data scheme' => [['data:text/html,<script>alert(1)</script>']],
            'vbscript scheme' => [['vbscript:msgbox(1)']],
            'file scheme' => [['file:///etc/passwd']],
        ];
    }

    #[Test]
    #[DataProvider('invalidRedirectUris')]
    public function admin_cannot_update_a_client_with_an_invalid_redirect_uri(mixed $redirectUris): void
    {
        $response = $this->updateClient('client-to-update', ['redirectUris' => $redirectUris]);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertEquals(['https://example.com/cb'], Client::query()->find('client-to-update')->redirect_uris);
    }

    #[Test]
    #[DataProvider('invalidRedirectUris')]
    public function admin_cannot_create_a_client_with_an_invalid_redirect_uri(mixed $redirectUris): void
    {
        $response = $this->send(
            $this->request('POST', '/api/oauth-provider-clients', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'oauth-provider-clients',
                        'attributes' => [
                            'name' => 'Bad Redirect',
                            'redirectUris' => $redirectUris,
                        ],
                    ],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertNull(Client::query()->where('name', 'Bad Redirect')->first());
    }

    #[Test]
    public function admin_can_set_https_and_loopback_redirect_uris(): void
    {
        $uris = ['https://app.example.com/cb', 'http://127.0.0.1:8080/cb', 'http://localhost/cb'];

        $response = $this->updateClient('client-to-update', ['redirectUris' => $uris]);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals($uris, Client::query()->find('client-to-update')->redirect_uris);
    }

    #[Test]
    public function admin_can_set_private_use_scheme_redirect_uris_for_native_apps(): void
    {
        // RFC 8252 §7.1: native apps registered by an admin may use their own scheme.
        $uris = ['com.example.app:/oauth/callback', 'myapp://callback'];

        $response = $this->updateClient('client-to-update', ['redirectUris' => $uris]);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals($uris, Client::query()->find('client-to-update')->redirect_uris);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function updateClient(string $id, array $attributes): \Psr\Http\Message\ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', "/api/oauth-provider-clients/$id", [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'oauth-provider-clients',
                        'id' => $id,
                        'attributes' => $attributes,
                    ],
                ],
            ])->withAttribute('bypassCsrfToken', true)
        );
    }
}
