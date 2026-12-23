<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api;

use Flarum\Api\Resource\GroupResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class RequiredOnUpdateTest extends TestCase
{
    public static function requests(): array
    {
        $always = ['requiredOnUpdate'];
        $with = ['requiredOnUpdateWith', ['color']];
        $without = ['requiredOnUpdateWithout', ['color']];

        return [
            'update, missing' => [$always, 'PATCH', [], 422],
            'update, sent' => [$always, 'PATCH', ['reason' => 'Because'], 200],
            'create, missing' => [$always, 'POST', [], 201],

            'with: update, missing, other sent' => [$with, 'PATCH', ['color' => '#ffffff'], 422],
            'with: update, missing, other missing' => [$with, 'PATCH', [], 200],
            'with: update, both sent' => [$with, 'PATCH', ['color' => '#ffffff', 'reason' => 'Because'], 200],
            'with: create, missing, other sent' => [$with, 'POST', ['color' => '#ffffff'], 201],

            'without: update, missing, other missing' => [$without, 'PATCH', [], 422],
            'without: update, missing, other sent' => [$without, 'PATCH', ['color' => '#ffffff'], 200],
            'without: update, sent, other missing' => [$without, 'PATCH', ['reason' => 'Because'], 200],
            'without: create, both missing' => [$without, 'POST', [], 201],
        ];
    }

    #[Test]
    #[DataProvider('requests')]
    public function field_is_required_only_when_updating(array $rule, string $method, array $attributes, int $status)
    {
        $name = array_shift($rule);

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->fields(fn (): array => [
                    Schema\Str::make('reason')
                        ->get(fn (): null => null)
                        ->set(fn (): null => null)
                        ->writable()
                        ->$name(...$rule),
                ])
        );

        $response = $this->send(
            $this->request($method, $method === 'POST' ? '/api/groups' : '/api/groups/'.Group::MODERATOR_ID, [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => $attributes + ['nameSingular' => 'Tester', 'namePlural' => 'Testers']]],
            ])
        );

        $body = (string) $response->getBody();

        $this->assertEquals($status, $response->getStatusCode(), $body);

        if ($status === 422) {
            $this->assertEquals(
                ['/data/attributes/reason'],
                array_column(array_column(json_decode($body, true)['errors'], 'source'), 'pointer'),
                $body
            );
        }
    }
}
