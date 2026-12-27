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
use Flarum\Api\Endpoint\Concerns\HandlesPrecognition;
use Flarum\Api\Endpoint\Create;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\Endpoint\Update;
use Flarum\Api\Resource\GroupResource;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Tobyz\JsonApiServer\Exception\UnprocessableEntityException;

class OptInTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use PrecognitionTestHelpers;

    protected function dryRun(string $method, string $path, string $name = 'precog'): ResponseInterface
    {
        return $this->send($this->precognitive($this->jsonRequest($method, $path, [
            'data' => ['type' => 'groups', 'attributes' => ['nameSingular' => $name, 'namePlural' => 'precogs']],
        ], 1)));
    }

    protected function assertRefused(ResponseInterface $response): void
    {
        $this->assertEquals(400, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('precognition_not_supported', $this->errorCode($response));
    }

    #[Test]
    public function an_update_with_its_own_action_is_refused_unless_it_opted_in()
    {
        $ran = false;

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpointsBefore('update', fn (): array => [
                    Update::make('mine')->route('PATCH', '/mine')->action(function () use (&$ran): array {
                        $ran = true;

                        return [];
                    }),
                ])
        );

        $this->assertRefused($this->dryRun('PATCH', '/api/groups/mine'));
        $this->assertFalse($ran);
    }

    #[Test]
    public function a_create_is_refused_unless_it_opted_in()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoints(fn (): array => [
                    Create::make('draft')->route('POST', '/drafts')->admin(),
                ])
        );

        $this->assertRefused($this->dryRun('POST', '/api/groups/drafts'));
    }

    #[Test]
    public function another_extension_can_opt_an_endpoint_in()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoints(fn (): array => [
                    Update::make('profile')->route('PATCH', '/{id}/profile')->admin(),
                ]),
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint('profile', fn (Update $endpoint): Update => $endpoint->precognitive())
        );

        $invalid = $this->dryRun('PATCH', '/api/groups/4/profile', '');
        $valid = $this->dryRun('PATCH', '/api/groups/4/profile');

        $this->assertEquals(422, $invalid->getStatusCode(), (string) $invalid->getBody());
        $this->assertEquals(204, $valid->getStatusCode(), (string) $valid->getBody());
    }

    #[Test]
    public function another_extension_can_opt_a_core_endpoint_out()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint('create', fn (Create $endpoint): Create => $endpoint->precognitive(false))
        );

        $this->assertRefused($this->dryRun('POST', '/api/groups'));
        $this->assertEquals(0, Group::query()->where('name_singular', 'precog')->count());
    }

    #[Test]
    public function a_custom_endpoint_class_can_opt_in()
    {
        $ran = false;

        $action = function () use (&$ran): array {
            $ran = true;

            return [];
        };

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoints(fn (): array => [
                    PrecognitiveEndpoint::make('import')->route('POST', '/import')->admin()->action($action)->precognitive(),
                    PrecognitiveEndpoint::make('merge')->route('POST', '/merge')->admin()->action($action),
                ])
        );

        $invalid = $this->dryRun('POST', '/api/groups/import', '');
        $valid = $this->dryRun('POST', '/api/groups/import');

        $this->assertEquals(422, $invalid->getStatusCode(), (string) $invalid->getBody());
        $this->assertEquals(204, $valid->getStatusCode(), (string) $valid->getBody());
        $this->assertRefused($this->dryRun('POST', '/api/groups/merge'));
        $this->assertFalse($ran);
    }
}

class PrecognitiveEndpoint extends Endpoint
{
    use HandlesPrecognition;

    protected function validatePrecognitive(Context $context): void
    {
        if (! Arr::get($context->body(), 'data.attributes.nameSingular')) {
            throw new UnprocessableEntityException([['detail' => 'A name is needed.']]);
        }
    }
}
