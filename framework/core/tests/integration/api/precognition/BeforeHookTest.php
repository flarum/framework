<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\precognition;

require_once __DIR__.'/PrecognitionTestHelpers.php';

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Create;
use Flarum\Api\Endpoint\Update;
use Flarum\Api\Resource\GroupResource;
use Flarum\Api\Resource\UserResource;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class BeforeHookTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use PrecognitionTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    public static function names(): array
    {
        return [
            'valid body' => ['Renamed'],
            'invalid body' => [''],
        ];
    }

    #[Test]
    #[DataProvider('names')]
    public function authorization_in_a_before_hook_comes_before_validation(string $name)
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoints(fn (): array => [
                    Update::make('profile')
                        ->route('PATCH', '/{id}/profile')
                        ->before(function (Context $context): void {
                            $context->getActor()->assertAdmin();
                        })
                        ->precognitive(),
                ])
        );

        $response = $this->send($this->precognitive($this->jsonRequest('PATCH', '/api/groups/4/profile', [
            'data' => ['type' => 'groups', 'id' => '4', 'attributes' => ['nameSingular' => $name, 'namePlural' => 'Renamed']],
        ], 2)));

        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
    }

    public static function writes(): array
    {
        return [
            'create' => ['create', 'POST', '/api/groups', 201],
            'update' => ['update', 'PATCH', '/api/groups/4', 200],
        ];
    }

    #[Test]
    #[DataProvider('writes')]
    public function a_before_hook_can_rewrite_the_body(string $endpoint, string $method, string $path, int $status)
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint($endpoint, fn (Create|Update $endpoint): Create|Update => $endpoint->before(function (Context $context): void {
                    // `$context->body()` would cache the body as it was sent.
                    $context->request = $context->request->withParsedBody(
                        Arr::except((array) $context->request->getParsedBody(), 'data.attributes.captcha')
                    );
                }))
        );

        $body = ['data' => ['type' => 'groups', 'attributes' => ['nameSingular' => 'precog', 'namePlural' => 'precogs', 'captcha' => 'token']]];

        $precognitive = $this->send($this->precognitive($this->jsonRequest($method, $path, $body, 1)));

        $this->assertEquals(204, $precognitive->getStatusCode(), (string) $precognitive->getBody());
        $this->assertEquals(0, Group::query()->where('name_singular', 'precog')->count());

        $normal = $this->send($this->jsonRequest($method, $path, $body, 1));

        $this->assertEquals($status, $normal->getStatusCode(), (string) $normal->getBody());
        $this->assertEquals(1, Group::query()->where('name_singular', 'precog')->count());
    }

    #[Test]
    #[DataProvider('usernames')]
    public function a_before_hook_added_to_a_core_endpoint_refuses_without_validating(string $username)
    {
        $this->extend(
            (new Extend\ApiResource(UserResource::class))
                ->endpoint('create', fn (Create $endpoint): Create => $endpoint->before(function (Context $context): void {
                    $context->getActor()->assertAdmin();
                }))
        );

        $response = $this->send($this->precognitive($this->jsonRequest('POST', '/api/users', ['data' => ['type' => 'users', 'attributes' => [
            'username' => $username, 'email' => 'newcomer@machine.local', 'password' => 'long-enough-password',
        ]]])));

        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('permission_denied', $this->errorCode($response));
    }

    public static function usernames(): array
    {
        return [
            'free' => ['newcomer'],
            'taken' => ['normal'],
        ];
    }
}
