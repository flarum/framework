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
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Tobyz\JsonApiServer\Exception\UnprocessableEntityException;

class ExtendedEndpointsTest extends TestCase
{
    use PrecognitionTestHelpers;

    protected function addEndpoints(Endpoint ...$endpoints): void
    {
        $this->extend((new Extend\ApiResource(GroupResource::class))->endpoints(fn (): array => $endpoints));
    }

    protected function dryRun(string $method, string $path, array $attributes = []): ResponseInterface
    {
        return $this->send($this->precognitive($this->jsonRequest($method, $path, 1, [
            'data' => ['attributes' => $attributes + ['nameSingular' => 'precog', 'namePlural' => 'precogs']],
        ])));
    }

    #[Test]
    public function create_and_update_endpoints_are_refused_unless_they_opted_in()
    {
        $ran = false;

        $action = function () use (&$ran): array {
            $ran = true;

            return [];
        };

        $this->addEndpoints(
            Create::make('draft')->route('POST', '/drafts')->action($action),
            Update::make('profile')->route('PATCH', '/{id}/profile')->action($action),
        );

        $this->assertRefused($this->dryRun('POST', '/api/groups/drafts'));
        $this->assertRefused($this->dryRun('PATCH', '/api/groups/4/profile'));
        $this->assertFalse($ran);
    }

    #[Test]
    public function an_extension_can_opt_other_endpoints_in_and_out()
    {
        $this->addEndpoints(Update::make('profile')->route('PATCH', '/{id}/profile'));

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint('profile', fn (Update $endpoint): Update => $endpoint->precognitive())
                ->endpoint('create', fn (Create $endpoint): Create => $endpoint->precognitive(false))
        );

        $this->assertEquals(204, $this->dryRun('PATCH', '/api/groups/4/profile')->getStatusCode());
        $this->assertRefused($this->dryRun('POST', '/api/groups'));
    }

    #[Test]
    public function a_custom_endpoint_class_validates_without_running_its_action()
    {
        $ran = false;

        $this->addEndpoints(
            PrecognitiveEndpoint::make('import')->route('POST', '/import')->precognitive()->action(function () use (&$ran): array {
                $ran = true;

                return [];
            })
        );

        $this->assertEquals(422, $this->dryRun('POST', '/api/groups/import', ['nameSingular' => ''])->getStatusCode());
        $this->assertEquals(204, $this->dryRun('POST', '/api/groups/import')->getStatusCode());
        $this->assertFalse($ran);
    }

    #[Test]
    public function endpoint_names_may_contain_dots()
    {
        $this->addEndpoints(Update::make('profile.save')->route('PUT', '/{id}/profile')->precognitive());

        $this->assertEquals(204, $this->dryRun('PUT', '/api/groups/4/profile')->getStatusCode());
    }

    #[Test]
    public function an_overridden_assert_data_valid_is_called()
    {
        $this->addEndpoints(UpdateWithValidationOverride::make('override')->route('PATCH', '/{id}/override')->precognitive());

        $this->assertEquals(422, $this->dryRun('PATCH', '/api/groups/4/override')->getStatusCode());
    }

    public static function groupWrites(): array
    {
        return [
            'create' => ['create', 'POST', '/api/groups'],
            'update' => ['update', 'PATCH', '/api/groups/4'],
        ];
    }

    #[Test]
    #[DataProvider('groupWrites')]
    public function authorization_in_a_before_hook_comes_before_validation(string $endpoint, string $method, string $path)
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint($endpoint, fn (Create|Update $endpoint): Create|Update => $endpoint->before(fn (): never => throw new PermissionDeniedException))
        );

        $this->assertEquals(403, $this->dryRun($method, $path, ['nameSingular' => ''])->getStatusCode());
    }

    #[Test]
    #[DataProvider('groupWrites')]
    public function a_before_hook_can_rewrite_the_body(string $endpoint, string $method, string $path)
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint($endpoint, fn (Create|Update $endpoint): Create|Update => $endpoint->before(function (Context $context): void {
                    $context->request = $context->request->withParsedBody(
                        Arr::except((array) $context->request->getParsedBody(), 'data.attributes.captcha')
                    );
                }))
        );

        $this->assertEquals(204, $this->dryRun($method, $path, ['captcha' => 'token'])->getStatusCode());
    }

    #[Test]
    public function setters_after_hooks_and_a_replaced_action_do_not_run()
    {
        $ran = [];

        $record = function (string $name, Group $group) use (&$ran): Group {
            $ran[] = $name;

            return $group;
        };

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->field('nameSingular', fn (Schema\Str $field): Schema\Str => $field->set(fn (Group $group): Group => $record('setter', $group)))
                ->endpoint('create', fn (Create $endpoint): Create => $endpoint->after(fn (Context $context, Group $group): Group => $record('after', $group)))
                ->endpoint('update', fn (Update $endpoint): Update => $endpoint->action(fn (Context $context): Group => $record('action', $context->model)))
        );

        $this->assertEquals(204, $this->dryRun('POST', '/api/groups')->getStatusCode());
        $this->assertEquals(204, $this->dryRun('PATCH', '/api/groups/4')->getStatusCode());
        $this->assertSame([], $ran);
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

class UpdateWithValidationOverride extends Update
{
    protected function assertDataValid(\Tobyz\JsonApiServer\Context $context, array $data): void
    {
        throw new UnprocessableEntityException([['detail' => 'Always invalid.']]);
    }
}
