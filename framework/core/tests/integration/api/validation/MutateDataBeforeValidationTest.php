<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\validation;

use Flarum\Api\Resource\GroupResource;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tobyz\JsonApiServer\Context;

class MutateDataBeforeValidationTest extends TestCase
{
    public static function endpoints(): array
    {
        return [
            'create' => ['POST', '/api/lowercasing-groups', 201],
            'update' => ['PATCH', '/api/lowercasing-groups/'.Group::MODERATOR_ID, 200],
        ];
    }

    #[Test]
    #[DataProvider('endpoints')]
    public function the_changed_data_is_validated_and_saved(string $method, string $path, int $status)
    {
        $this->extend(new Extend\ApiResource(LowercasingGroupResource::class));

        $response = $this->send(
            $this->request($method, $path, [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'lowercasing-groups', 'attributes' => ['nameSingular' => 'TESTER', 'namePlural' => 'Testers']]],
            ])
        );

        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('tester', Group::query()->where('name_plural', 'Testers')->value('name_singular'));
    }
}

class LowercasingGroupResource extends GroupResource
{
    public function type(): string
    {
        return 'lowercasing-groups';
    }

    public function fields(): array
    {
        return array_map(
            fn ($field) => $field->name === 'nameSingular' ? $field->rule('in:tester') : $field,
            parent::fields()
        );
    }

    public function mutateDataBeforeValidation(Context $context, array $data): array
    {
        $data['attributes']['nameSingular'] = strtolower($data['attributes']['nameSingular']);

        return $data;
    }
}
