<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api;

use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema\Relationship\ToOne;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ToOneRelationshipDataTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private mixed $received = 'not set';

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
        ]);

        $this->extend(
            (new Extend\ApiResource(UserResource::class))->fields(fn (): array => [
                $this->relationship('single')->type('users'),
                $this->relationship('polymorphic')->type(['users', 'groups']),
                $this->relationship('custom')->type('users')->deserialize(fn (mixed $value) => $value),
            ])
        );
    }

    #[Test]
    #[DataProvider('malformedData')]
    public function data_that_is_not_an_identifier_object_is_rejected(string $relationship, mixed $data): void
    {
        $response = $this->update($relationship, $data);

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(400, $response->getStatusCode(), json_encode($body));
        $this->assertEquals("/data/relationships/$relationship/data", $body['errors'][0]['source']['pointer']);
        $this->assertSame('not set', $this->received);
    }

    public static function malformedData(): array
    {
        return [
            'string' => ['single', 'x'],
            'integer' => ['single', 1],
            'true' => ['single', true],
            'false' => ['single', false],
            'polymorphic, string' => ['polymorphic', 'x'],
            'polymorphic, integer' => ['polymorphic', 1],
            'polymorphic, true' => ['polymorphic', true],
            'polymorphic, false' => ['polymorphic', false],
            'polymorphic, no type' => ['polymorphic', ['id' => '2']],
        ];
    }

    #[Test]
    #[DataProvider('acceptedData')]
    public function an_identifier_object_or_null_is_accepted(string $relationship, ?array $data, ?int $id): void
    {
        $response = $this->update($relationship, $data);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotSame('not set', $this->received);
        $this->assertSame($id, $this->received?->id);
    }

    public static function acceptedData(): array
    {
        return [
            'null' => ['single', null, null],
            'string id' => ['single', ['type' => 'users', 'id' => '2'], 2],
            'integer id' => ['single', ['type' => 'users', 'id' => 2], 2],
            'no type' => ['single', ['id' => '2'], 2],
            'polymorphic' => ['polymorphic', ['type' => 'users', 'id' => '2'], 2],
        ];
    }

    #[Test]
    #[DataProvider('customData')]
    public function a_custom_deserializer_gets_the_value_as_sent(mixed $data): void
    {
        $response = $this->update('custom', $data);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['data' => $data], $this->received);
    }

    public static function customData(): array
    {
        return [
            'string' => ['x'],
            'no type' => [['id' => '2']],
        ];
    }

    #[Test]
    public function a_relationship_without_a_data_key_is_rejected(): void
    {
        $response = $this->updateWith(['single' => ['id' => '2']]);

        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(400, $response->getStatusCode(), json_encode($body));
        $this->assertEquals('/data/relationships/single', $body['errors'][0]['source']['pointer']);
        $this->assertSame('not set', $this->received);
    }

    private function relationship(string $name): ToOne
    {
        return ToOne::make($name)
            ->nullable()
            ->writable()
            ->get(fn (): null => null)
            ->set(function (User $user, mixed $value): void {
                $this->received = $value;
            });
    }

    private function update(string $relationship, mixed $data): ResponseInterface
    {
        return $this->updateWith([$relationship => ['data' => $data]]);
    }

    private function updateWith(array $relationships): ResponseInterface
    {
        return $this->send($this->request('PATCH', '/api/users/2', [
            'authenticatedAs' => 1,
            'json' => ['data' => [
                'type' => 'users',
                'id' => '2',
                'relationships' => $relationships,
            ]],
        ]));
    }
}
