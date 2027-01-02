<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Flarum\Api\Context;
use Flarum\Api\Describe\DescribeContext;
use Flarum\Api\Describe\ResourceDescriber;
use Flarum\Api\Endpoint;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\GroupResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Validation\Rule;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Tobyz\JsonApiServer\Schema\Field\Field;
use Tobyz\JsonApiServer\Schema\Type;

class InferenceTest extends TestCase
{
    private function describe(string $type = 'groups', ServerRequest $request = new ServerRequest): array
    {
        $container = $this->app()->getContainer();

        return $container->make(ResourceDescriber::class)->describe(
            $container->make(JsonApi::class)->getResource($type),
            User::find(1),
            $request
        );
    }

    /** @return array<string, array<string, mixed>> the groups resource's fields by name, with the given ones added */
    private function describeFields(Field ...$fields): array
    {
        $this->extend((new Extend\ApiResource(GroupResource::class))->fields(fn () => $fields));

        return array_column($this->describe()['fields'], null, 'name');
    }

    private function assertLeftToServer(array $field): void
    {
        $this->assertTrue($field['requiredConditional'] ?? false, $field['name']);

        foreach (['required', 'requiredWhen', 'constraints', 'constraintsOnUpdate'] as $key) {
            $this->assertArrayNotHasKey($key, $field, $field['name']);
        }
    }

    #[Test]
    public function a_field_is_described_as_far_as_its_closures_allow()
    {
        $throws = fn () => throw new RuntimeException('row dependent');

        $fields = $this->describeFields(
            Schema\Str::make('readOnly'),
            Schema\Str::make('createOnly')->writableOnCreate(),
            Schema\Str::make('existingOnly')->writable(fn (Group $group) => $group->exists),
            Schema\Str::make('updateMode')->writable(fn ($model, Context $context) => $context instanceof DescribeContext && $context->mode() === 'update'),
            Schema\Str::make('visibleThrows')->visible($throws)->writable(),
            // Called with the context alone for the list, else with the model first.
            Schema\Str::make('visibleInList')->visible(fn (...$args) => end($args)->mode() === 'index' ?: $throws()),
            Schema\Str::make('writableThrows')->writable($throws)->default('x'),
        );

        $this->assertSame(['name' => 'readOnly', 'kind' => 'string', 'label' => 'Read only'], $fields['readOnly']);
        $this->assertSame(['create' => true], $fields['createOnly']['writable']);
        $this->assertSame(['update' => true], $fields['existingOnly']['writable']);
        $this->assertSame(['update' => true], $fields['updateMode']['writable']);
        $this->assertFalse($fields['visibleThrows']['visible']);
        $this->assertArrayNotHasKey('visible', $fields['visibleInList']);

        $this->assertTrue($fields['writableThrows']['conditional']);
        $this->assertSame(['create' => true, 'update' => true], $fields['writableThrows']['writable']);
        $this->assertArrayNotHasKey('default', $fields['writableThrows']);
    }

    #[Test]
    public function closures_see_the_actor_but_no_query_body_or_route()
    {
        $seen = null;
        $probe = Schema\Str::make('probe')->visible(function (...$args) use (&$seen) {
            $context = end($args);
            $seen = [
                $context->getActor()->id,
                $context->request->getQueryParams(),
                $context->request->getParsedBody(),
                $context->request->getAttribute('routeParameters'),
            ];

            return true;
        });

        $this->extend((new Extend\ApiResource(GroupResource::class))->fields(fn () => [$probe]));

        $this->describe('groups', (new ServerRequest)
            ->withQueryParams(['filter' => ['q' => 'x']])
            ->withParsedBody(['data' => ['type' => 'groups']])
            ->withAttribute('routeParameters', ['id' => '1']));

        $this->assertSame([1, [], null, null], $seen);
    }

    #[Test]
    public function describing_writes_nothing()
    {
        $this->database()->enableQueryLog();

        array_map($this->describe(...), ['users', 'groups', 'access-tokens']);

        foreach ($this->database()->getQueryLog() as ['query' => $query]) {
            $this->assertStringStartsWith('select', $query);
        }
    }

    #[Test]
    public function a_type_gives_the_kind_but_no_constraints()
    {
        $fields = $this->describeFields(
            Schema\Integer::make('integer'),
            Schema\Number::make('number')->type(Type\Number::make()->maximum(1))->writable(),
            Schema\DateTime::make('datetime'),
            Schema\Date::make('date'),
            Schema\Arr::make('array'),
            Schema\Boolean::make('boolean'),
            Schema\Relationship\ToOne::make('toOne')->type('users'),
            Schema\Relationship\ToMany::make('toMany')->type('users'),
        );

        foreach (['integer', 'number', 'datetime', 'date', 'array', 'boolean', 'toOne', 'toMany'] as $kind) {
            $this->assertSame($kind, $fields[$kind]['kind']);
        }

        // The server doesn't enforce those of a type.
        $this->assertArrayNotHasKey('constraints', $fields['number']);
    }

    #[Test]
    public function rules_are_described_per_write_mode()
    {
        $rules = fn (string $name) => Schema\Str::make($name)
            ->requiredOnCreateWithout(['color'])
            ->requiredOnUpdateWith(['isHidden'])
            ->rule('max:10', fn (Context $context) => $context->creating())
            ->rule('max:20', fn (Context $context) => $context->updating());

        $fields = $this->describeFields($rules('both')->writable(), $rules('updateOnly')->writableOnUpdate());

        $this->assertSame([
            'create' => [['rule' => 'without', 'fields' => ['color']]],
            'update' => [['rule' => 'with', 'fields' => ['isHidden']]],
        ], $fields['both']['requiredWhen']);
        $this->assertSame(['maxLength' => 10], $fields['both']['constraints']);
        $this->assertSame(['maxLength' => 20], $fields['both']['constraintsOnUpdate']);

        $this->assertSame(['update'], array_keys($fields['updateOnly']['requiredWhen']));
        $this->assertSame(['maxLength' => 20], $fields['updateOnly']['constraints']);
        $this->assertArrayNotHasKey('constraintsOnUpdate', $fields['updateOnly']);
    }

    #[Test]
    public function a_default_decides_what_create_requires()
    {
        $closure = fn () => throw new RuntimeException('evaluated');
        $without = [['rule' => 'without', 'fields' => ['color']]];
        $always = ['required' => ['create' => true, 'update' => true]];
        $onUpdate = ['required' => ['update' => true]];
        $filledOnCreate = ['constraints' => ['filled' => true], 'constraintsOnUpdate' => new stdClass];

        $cases = [
            [Schema\Str::make('static')->required()->default('x'), $onUpdate + $filledOnCreate],
            [Schema\Boolean::make('false')->required()->default(false), $onUpdate + $filledOnCreate],
            [Schema\Str::make('null')->required()->default(null), $always],
            [Schema\Str::make('closure')->required()->default($closure), $onUpdate + $filledOnCreate + ['requiredConditional' => true]],
            [Schema\Str::make('closureNotRequired')->maxLength(5)->default($closure), ['constraints' => ['maxLength' => 5]]],
            [Schema\Str::make('staticConditional')->requiredWithout(['color'], true)->default('x'), ['requiredWhen' => ['update' => $without]]],
            [Schema\Str::make('staticRuleWhen')->rule(fn () => Rule::when(true, ['nullable']), fn (Context $context) => $context->creating())->default('x'), ['requiredConditional' => true]],
            [Schema\Relationship\ToOne::make('relation')->type('groups')->required()->default(['data' => ['type' => 'groups', 'id' => '1']]), $onUpdate],
            [Schema\Relationship\ToMany::make('emptyRelation')->type('groups')->required()->default(['data' => []]), $always],
        ];

        $fields = $this->describeFields(...array_map(fn (array $case) => $case[0]->writable(), $cases));
        $keys = array_flip(['required', 'requiredWhen', 'requiredConditional', 'constraints', 'constraintsOnUpdate']);

        foreach ($cases as [$field, $expected]) {
            $this->assertEquals($expected, array_intersect_key($fields[$field->name], $keys), $field->name);
        }
    }

    #[Test]
    public function a_condition_is_described_only_if_its_reference_resolves()
    {
        $cases = [
            'attributeToAttribute' => [Schema\Str::class, 'attribute', 'attribute'],
            'attributeToRelationship' => [Schema\Str::class, 'relationships.relation', 'relation'],
            'attributeToBareRelationship' => [Schema\Str::class, 'relation', null],
            'attributeToAttributeAsRelationship' => [Schema\Str::class, 'relationships.attribute', null],
            'attributeToKeyInAttribute' => [Schema\Str::class, 'attribute.key', null],
            'relationshipToRelationship' => [Schema\Relationship\ToOne::class, 'relation', 'relation'],
            'relationshipToAttribute' => [Schema\Relationship\ToOne::class, 'attributes.attribute', 'attribute'],
            'relationshipToBareAttribute' => [Schema\Relationship\ToOne::class, 'attribute', null],
        ];

        $fields = $this->describeFields(
            Schema\Str::make('attribute')->writable(),
            Schema\Relationship\ToOne::make('relation')->type('groups')->writable(),
            ...array_map(
                fn (string $name, array $case) => $case[0]::make($name)->rule("required_without:$case[1]")->writableOnCreate(),
                array_keys($cases),
                array_values($cases)
            )
        );

        foreach ($cases as $name => [, , $resolved]) {
            if ($resolved) {
                $this->assertSame(['create' => [['rule' => 'without', 'fields' => [$resolved]]]], $fields[$name]['requiredWhen'], $name);
                $this->assertArrayNotHasKey('requiredConditional', $fields[$name], $name);
            } else {
                $this->assertLeftToServer($fields[$name]);
            }
        }
    }

    #[Test]
    public function a_condition_on_a_date_or_list_value_is_left_to_the_server()
    {
        $fields = $this->describeFields(
            Schema\DateTime::make('date')->writable(),
            Schema\Arr::make('list')->writable(),
            Schema\Str::make('ifDate')->rule('required_if:date,2026-01-01')->writable(),
            Schema\Str::make('unlessList')->rule('required_unless:list,a')->writable(),
            Schema\Str::make('withDate')->rule('required_with:date')->writableOnCreate(),
        );

        $this->assertLeftToServer($fields['ifDate']);
        $this->assertLeftToServer($fields['unlessList']);
        $this->assertSame(['create' => [['rule' => 'with', 'fields' => ['date']]]], $fields['withDate']['requiredWhen']);
    }

    #[Test]
    public function a_condition_on_a_server_side_value_is_left_to_the_server()
    {
        $deserialized = fn (string $name) => Schema\Str::make($name)->hidden()->deserialize(fn (?string $value) => $value);

        // By name: the field, and the modes in which the client can judge a condition on it.
        $cases = [
            'published' => [Schema\Str::make('published')->default('x')->writable(), ['create', 'update']],
            'emptyDefault' => [Schema\Str::make('emptyDefault')->default(null)->writable(), ['create', 'update']],
            'closureDefault' => [Schema\Str::make('closureDefault')->default(fn () => 'x')->writable(), ['update']],
            'withoutInput' => [Schema\Str::make('withoutInput')->default('x')->widget('hidden')->writable(), ['update']],
            'hideable' => [Schema\Str::make('hideable')->default('x')->visibleWhen('with:color')->writable(), ['update']],
            'deserialized' => [$deserialized('deserialized')->writable(), []],
            'deserializedOnCreate' => [$deserialized('deserializedOnCreate')->writableOnCreate(), ['update']],
            'neverDeserialized' => [$deserialized('neverDeserialized'), ['create', 'update']],
            'deserializedDefault' => [$deserialized('deserializedDefault')->default(''), ['update']],
        ];

        $fields = $this->describeFields(
            ...array_column($cases, 0),
            ...array_map(
                fn (string $name) => Schema\Str::make("{$name}Dependent")->requiredWith([$name], true)->requiredWith(['color'], true)->writable(),
                array_keys($cases)
            )
        );

        foreach ($cases as $name => [, $judged]) {
            $color = ['rule' => 'with', 'fields' => ['color']];
            $both = [['rule' => 'with', 'fields' => [$name]], $color];
            $dependent = $fields["{$name}Dependent"];

            $this->assertSame([
                'create' => in_array('create', $judged) ? $both : [$color],
                'update' => in_array('update', $judged) ? $both : [$color],
            ], $dependent['requiredWhen'], $name);
            $this->assertSame(count($judged) < 2, $dependent['requiredConditional'] ?? false, $name);
        }
    }

    #[Test]
    public function a_deserialized_field_is_left_to_the_server()
    {
        $field = fn (string $name) => Schema\Str::make($name)->requiredOnCreate()->maxLength(5)->default('abc')->writable();

        $fields = $this->describeFields(
            $field('deserialized')->deserialize(fn (string $value) => trim($value)),
            $field('ownType')->type(new class extends Type\Str {
                public function deserialize(mixed $value): mixed
                {
                    return strtolower($value);
                }
            }),
            $field('inheritingType')->type(new class extends Type\Str {
            }),
            Schema\Relationship\ToOne::make('relation')->type('users')->required()->deserialize(fn (mixed $value) => $value)->writable(),
        );

        $this->assertLeftToServer($fields['deserialized']);
        $this->assertSame('abc', $fields['deserialized']['default']);
        $this->assertLeftToServer($fields['ownType']);
        $this->assertLeftToServer($fields['relation']);
        $this->assertSame(5, $fields['inheritingType']['constraints']['maxLength']);
    }

    #[Test]
    public function a_resource_that_mutates_its_data_is_left_to_the_server()
    {
        $this->extend((new Extend\ApiResource(ScratchMutatingGroupResource::class))->describable());

        $writable = array_filter($this->describe('scratch-mutating-groups')['fields'], fn (array $field) => isset($field['writable']));

        $this->assertNotEmpty($writable);
        array_map($this->assertLeftToServer(...), $writable);
    }

    #[Test]
    public function a_field_whose_rules_cannot_be_inspected_is_left_to_the_server()
    {
        $fields = $this->describeFields(
            (new class('unreadable') extends Schema\Str {
                public function getEvaluatedRules(Context $context): array
                {
                    // Not the expected shape, so reading it throws.
                    return ['required'];
                }
            })->writable()
        );

        $this->assertLeftToServer($fields['unreadable']);
    }

    #[Test]
    public function a_field_that_cannot_be_described_is_left_out_alone()
    {
        $fields = $this->describeFields(
            (new class('broken') extends Schema\Str {
                public function getValidationMessages(\Tobyz\JsonApiServer\Context $context): array
                {
                    throw new RuntimeException('cannot inspect');
                }
            })->writable()
        );

        $this->assertArrayNotHasKey('broken', $fields);
        $this->assertArrayHasKey('nameSingular', $fields);
    }

    #[Test]
    public function capabilities_follow_the_endpoints()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->removeEndpoints(['delete'])
                // The capability is checked without a model.
                ->endpoint('create', fn (Endpoint\Create $endpoint) => $endpoint->visible(fn (Context $context) => $context->model === null))
                ->endpoint('index', fn (Endpoint\Index $endpoint) => $endpoint->visible(fn () => throw new RuntimeException('fails closed')))
        );

        $this->assertSame(['list' => false, 'create' => true], $this->describe()['capabilities']);
    }

    #[Test]
    #[TestWith([true, false, false], 'refused')]
    #[TestWith([true, true, true], 'refused, but a row may allow it')]
    #[TestWith([false, false, false], 'no endpoint')]
    public function update_rules_are_only_sent_to_an_actor_who_may_update(bool $hasEndpoint, bool $hasRowAbility, bool $sent)
    {
        $groups = (new Extend\ApiResource(GroupResource::class))->rowAbilities($hasRowAbility ? [] : ['edit' => null]);

        $this->extend(
            $hasEndpoint
                ? $groups->endpoint('update', fn (Endpoint\Update $endpoint) => $endpoint->visible(false))
                : $groups->removeEndpoints(['update'])
        );

        $field = $this->describeFields(Schema\Str::make('field')->requiredOnUpdate()->writable())['field'];

        $this->assertSame(['create' => true] + ($sent ? ['update' => true] : []), $field['writable']);
        $this->assertSame($sent, isset($field['required']));
    }

    #[Test]
    public function the_response_has_every_key_and_empty_constraints_as_an_object()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint('index', fn (Endpoint\Index $endpoint) => $endpoint->defaultSort('-nameSingular')->paginate(10, 30))
                ->fields(fn () => [Schema\Str::make('field')->required()->default('x')->writable()])
        );

        $body = (string) $this->send($this->request('GET', '/api/resource-schemas/groups', ['authenticatedAs' => 1]))->getBody();
        $attributes = json_decode($body, true)['data']['attributes'];

        $this->assertSame(array_keys($this->describe()), array_keys($attributes));
        $this->assertSame('-nameSingular', $attributes['defaultSort']);
        $this->assertSame(['defaultLimit' => 10, 'maxLimit' => 30], $attributes['pagination']);
        $this->assertStringContainsString('"constraintsOnUpdate":{}', $body);
    }
}

class ScratchMutatingGroupResource extends GroupResource
{
    public function type(): string
    {
        return 'scratch-mutating-groups';
    }

    public function mutateDataBeforeValidation(\Tobyz\JsonApiServer\Context $context, array $data): array
    {
        return $data;
    }
}
