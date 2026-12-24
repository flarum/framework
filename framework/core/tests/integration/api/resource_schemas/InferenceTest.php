<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Closure;
use Flarum\Api\Context;
use Flarum\Api\Describe\DescribeContext;
use Flarum\Api\Describe\FieldDescriber;
use Flarum\Api\Describe\ResourceDescriber;
use Flarum\Api\Endpoint;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Resource\GroupResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Locale\LocaleManager;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laminas\Diactoros\ServerRequest;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use stdClass;
use Tobyz\JsonApiServer\Schema\Field\Relationship;
use Tobyz\JsonApiServer\Schema\Type;

class InferenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\ApiResource(ScratchGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchDeletableGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchRecordingGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchFullUserResource::class))->describable(),
            (new Extend\ApiResource(ScratchLockedGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchClosedGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchUpdateRefusedGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchRowEditableGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchRequestRecordingGroupResource::class))->describable(),
            (new Extend\ApiResource(ScratchMutatingGroupResource::class))->describable(),
        );

        ScratchRequestRecordingGroupResource::$seen = [];

        ScratchRecordingGroupResource::$newModelCalls = 0;
    }

    private function describe(string $type = 'scratch-groups', ?User $actor = null): array
    {
        /** @var JsonApi $api */
        $api = $this->app()->getContainer()->make(JsonApi::class);

        return $this->app()->getContainer()->make(ResourceDescriber::class)->describe(
            $api->getResource($type),
            $actor ?? User::find(1),
            new ServerRequest
        );
    }

    private function field(array $descriptor, string $name): ?array
    {
        foreach ($descriptor['fields'] as $field) {
            if ($field['name'] === $name) {
                return $field;
            }
        }

        return null;
    }

    #[Test]
    public function a_field_whose_visibility_throws_is_absent()
    {
        $this->assertNull($this->field($this->describe(), 'visibleThrows'));
    }

    #[Test]
    public function a_field_whose_writability_throws_is_conditional_and_writable()
    {
        $field = $this->field($this->describe(), 'writableThrows');

        $this->assertNotNull($field);
        $this->assertTrue($field['conditional']);
        $this->assertTrue($field['writable']['update']);
    }

    #[Test]
    public function a_create_only_field_reports_create_only()
    {
        $field = $this->field($this->describe(), 'createOnly');

        $this->assertSame(['create' => true], $field['writable']);
    }

    #[Test]
    public function enum_constraints_are_reported()
    {
        $field = $this->field($this->describe(), 'flavour');

        $this->assertSame(['a', 'b'], $field['constraints']['enum']);
    }

    #[Test]
    public function a_hidden_but_writable_field_is_reported_as_not_visible()
    {
        $field = $this->field($this->describe(), 'secret');

        $this->assertFalse($field['visible']);
        $this->assertTrue($field['writable']['create']);
    }

    #[Test]
    public function defaults_are_omitted()
    {
        $descriptor = $this->describe();

        $this->assertNoVisibleTrue($descriptor);
        $this->assertArrayNotHasKey('visible', $this->field($descriptor, 'plain'));
        $this->assertArrayNotHasKey('writable', $this->field($descriptor, 'plain'));
    }

    #[Test]
    public function closures_see_the_actor_but_not_the_describe_requests_query_body_or_route()
    {
        /** @var JsonApi $api */
        $api = $this->app()->getContainer()->make(JsonApi::class);

        $request = (new ServerRequest)
            ->withQueryParams(['filter' => ['q' => 'x'], 'page' => ['limit' => 5]])
            ->withParsedBody(['data' => ['type' => 'groups']])
            ->withAttribute('routeParameters', ['id' => '1']);

        $this->app()->getContainer()->make(ResourceDescriber::class)->describe(
            $api->getResource('scratch-request-recording-groups'),
            User::find(1),
            $request
        );

        $this->assertNotEmpty(ScratchRequestRecordingGroupResource::$seen);

        foreach (ScratchRequestRecordingGroupResource::$seen as $seen) {
            $this->assertSame([], $seen['query']);
            $this->assertNull($seen['body']);
            $this->assertNull($seen['route']);
            $this->assertSame(1, $seen['actor']);
        }
    }

    #[Test]
    public function closures_receive_a_describe_context_with_the_mode()
    {
        $field = $this->field($this->describe(), 'describeOnly');

        $this->assertSame(['update' => true], $field['writable']);
    }

    #[Test]
    public function a_model_dependent_closure_is_evaluated_against_the_synthetic_model()
    {
        $field = $this->field($this->describe(), 'existingOnly');

        $this->assertSame(['update' => true], $field['writable']);
    }

    #[Test]
    public function a_resource_not_opted_in_is_not_describable()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->describe('posts');
    }

    #[Test]
    public function an_extension_can_opt_in_a_resource_it_does_not_own()
    {
        $this->extend((new Extend\ApiResource(PostResource::class))->describable());

        $this->assertSame('/posts', $this->describe('posts')['endpoint']);
    }

    #[Test]
    public function a_field_whose_visibility_throws_is_hidden_but_reported_when_writable()
    {
        $field = $this->field($this->describe(), 'visibleThrowsWritable');

        $this->assertNotNull($field);
        $this->assertFalse($field['visible']);
        $this->assertSame(['create' => true, 'update' => true], $field['writable']);
    }

    #[Test]
    public function a_field_visible_in_one_read_mode_is_visible_even_if_another_throws()
    {
        $field = $this->field($this->describe(), 'showThrowsIndexVisible');

        $this->assertNotNull($field);
        $this->assertArrayNotHasKey('visible', $field);
    }

    #[Test]
    public function no_null_value_appears_anywhere_in_the_descriptor()
    {
        $this->assertNoNull($this->describe());
    }

    #[Test]
    public function a_type_gives_the_kind_but_no_constraints()
    {
        $descriptor = $this->describe();

        foreach (['createOnly' => 'string', 'plain' => 'integer', 'joinTime' => 'datetime', 'ratio' => 'number'] as $name => $kind) {
            $this->assertSame($kind, $this->field($descriptor, $name)['kind'], $name);
            $this->assertArrayNotHasKey('constraints', $this->field($descriptor, $name), $name);
        }
    }

    #[Test]
    public function integer_min_and_max_rules_are_reported_as_minimum_and_maximum()
    {
        $field = $this->field($this->describe(), 'rank');

        $this->assertSame(['integer' => true, 'minimum' => 1, 'maximum' => 9], $field['constraints']);
    }

    #[Test]
    public function a_custom_rule_with_a_protected_condition_is_described()
    {
        $field = $this->field($this->describe(), 'customCondition');

        $this->assertSame(['maxLength' => 20], $field['constraints']);
    }

    #[Test]
    public function a_field_whose_rules_cannot_be_inspected_fails_closed()
    {
        $this->app()->getContainer()->bind(FieldDescriber::class, ScratchThrowingFieldDescriber::class);

        $descriptor = $this->describe();
        $field = $this->field($descriptor, 'mandatory');

        $this->assertNotNull($field);
        $this->assertTrue($field['requiredConditional']);
        $this->assertArrayNotHasKey('required', $field);
        $this->assertArrayNotHasKey('constraints', $field);
        $this->assertSame(['create' => true, 'update' => true], $field['writable']);

        // Other fields are unaffected.
        $this->assertSame(['format' => 'uri'], $this->field($descriptor, 'website')['constraints']);
    }

    #[Test]
    public function the_url_rule_is_reported_as_the_uri_format()
    {
        $this->assertSame(['format' => 'uri'], $this->field($this->describe(), 'website')['constraints']);
    }

    #[Test]
    public function a_rule_whose_condition_fails_for_the_actor_is_not_reported()
    {
        $this->assertSame(['maxLength' => 50], $this->field($this->describe(), 'actorConditional')['constraints']);
    }

    #[Test]
    public function rule_objects_are_reported_but_closure_built_ones_are_left_to_the_server()
    {
        $descriptor = $this->describe();

        $this->assertArrayNotHasKey('constraints', $this->field($descriptor, 'enumByClosure'));

        $this->assertSame(['enum' => ['x', 'y']], $this->field($descriptor, 'inObject')['constraints']);

        // A deny-list is never published.
        $this->assertArrayNotHasKey('constraints', $this->field($descriptor, 'notInObject'));
    }

    #[Test]
    public function constraints_that_differ_on_update_are_reported_separately()
    {
        $field = $this->field($this->describe(), 'perModeConstraint');

        $this->assertSame(['maxLength' => 10], $field['constraints']);
        $this->assertSame(['maxLength' => 20], $field['constraintsOnUpdate']);
        $this->assertArrayNotHasKey('constraintsOnUpdate', $this->field($this->describe(), 'rank'));
    }

    #[Test]
    public function an_update_only_field_reports_its_update_constraints_as_constraints()
    {
        $field = $this->field($this->describe(), 'updateOnlyConstraint');

        $this->assertSame(['maxLength' => 20], $field['constraints']);
        $this->assertArrayNotHasKey('constraintsOnUpdate', $field);
    }

    #[Test]
    public function the_api_accepts_a_value_that_only_the_type_refuses()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                Schema\Number::make('ratio')
                    ->type(Type\Number::make()->maximum(1))
                    ->set(fn () => null)
                    ->writable(),
            ])
        );

        $this->assertArrayNotHasKey('constraints', $this->field($this->describe('groups'), 'ratio'));

        $response = $this->createGroup(['nameSingular' => 'Ratio', 'namePlural' => 'Ratios', 'ratio' => 5]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_condition_is_described_only_when_the_server_resolves_its_reference()
    {
        $fields = [
            Schema\Str::make('attribute')->writable(),
            Schema\Relationship\ToOne::make('relation')->type('groups')->writable(),
        ];
        $cases = [
            'attribute, bare attribute'               => [Schema\Str::class, 'attribute', 'attribute'],
            'attribute, prefixed relationship'        => [Schema\Str::class, 'relationships.relation', 'relation'],
            'attribute, prefixed attribute'           => [Schema\Str::class, 'attributes.attribute', null],
            'attribute, bare relationship'            => [Schema\Str::class, 'relation', null],
            'attribute, attribute as relationship'    => [Schema\Str::class, 'relationships.attribute', null],
            'attribute, value in an attribute'        => [Schema\Str::class, 'attribute.key', null],
            'relationship, bare relationship'         => [Schema\Relationship\ToOne::class, 'relation', 'relation'],
            'relationship, prefixed attribute'        => [Schema\Relationship\ToOne::class, 'attributes.attribute', 'attribute'],
            'relationship, prefixed relationship'     => [Schema\Relationship\ToOne::class, 'relationships.relation', null],
            'relationship, bare attribute'            => [Schema\Relationship\ToOne::class, 'attribute', null],
        ];

        foreach (array_values($cases) as $i => [$class, $reference]) {
            $fields[] = $class::make("case$i")->rule("required_without:$reference")->writable();
        }

        $this->extend((new Extend\ApiResource(ScratchGroupResource::class))->fields(fn () => $fields));

        $descriptor = $this->describe();

        foreach (array_keys($cases) as $i => $case) {
            $field = $this->field($descriptor, "case$i");
            $name = $cases[$case][2];
            $condition = [['rule' => 'without', 'fields' => [$name]]];

            $this->assertSame($name ? ['create' => $condition, 'update' => $condition] : null, $field['requiredWhen'] ?? null, $case);
            $this->assertSame($name === null, $field['requiredConditional'] ?? false, $case);
        }
    }

    #[Test]
    public function the_server_accepts_what_an_unresolved_condition_would_require()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                Schema\Str::make('secret')
                    ->rule('required_with:attributes.nameSingular')
                    ->set(fn () => null)
                    ->writable(),
            ])
        );

        $this->assertArrayNotHasKey('requiredWhen', $this->field($this->describe('groups'), 'secret'));

        $response = $this->createGroup(['nameSingular' => 'Ratio', 'namePlural' => 'Ratios']);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_rule_condition_that_throws_leaves_the_field_to_the_server()
    {
        $field = $this->field($this->describe(), 'conditionThrows');

        $this->assertTrue($field['requiredConditional'] ?? false);
        $this->assertArrayNotHasKey('required', $field);
        $this->assertArrayNotHasKey('constraints', $field);
    }

    #[Test]
    public function sometimes_with_required_is_filled_rather_than_required()
    {
        $field = $this->field($this->describe(), 'sometimesRequired');

        $this->assertArrayNotHasKey('required', $field);
        $this->assertSame(['filled' => true], $field['constraints'] ?? null);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function defaults(): array
    {
        $without = [['rule' => 'without', 'fields' => ['flavour']]];

        return [
            'static default' => ['defaultRequired', [
                'required' => ['update' => true],
                'constraints' => ['filled' => true],
                'constraintsOnUpdate' => new stdClass,
            ]],
            'static default that is falsy but not empty' => ['defaultFalse', [
                'required' => ['update' => true],
                'constraints' => ['filled' => true],
                'constraintsOnUpdate' => new stdClass,
            ]],
            'static default, conditional rule' => ['defaultRequiredWhen', ['requiredWhen' => ['update' => $without]]],
            'static default, undescribable rule' => ['defaultRequiredByClosure', []],
            'static default, relationship' => ['defaultRelationship', ['required' => ['update' => true]]],
            'null default, relationship' => ['defaultNullRelationship', ['required' => ['create' => true, 'update' => true]]],
            'empty default, relationship' => ['defaultEmptyRelationship', ['required' => ['create' => true, 'update' => true]]],
            'null default' => ['defaultNull', ['required' => ['create' => true, 'update' => true]]],
            'blank default' => ['defaultBlank', ['required' => ['create' => true, 'update' => true]]],
            'empty array default' => ['defaultEmptyArray', ['required' => ['create' => true, 'update' => true]]],
            'null default, conditional rule' => ['defaultNullRequiredWhen', ['requiredWhen' => ['create' => $without, 'update' => $without]]],
            'closure default' => ['closureDefaultRequired', [
                'required' => ['update' => true],
                'requiredConditional' => true,
                'constraints' => ['filled' => true],
                'constraintsOnUpdate' => new stdClass,
            ]],
            'closure default, conditional rule' => ['closureDefaultRequiredWhen', [
                'requiredWhen' => ['update' => $without],
                'requiredConditional' => true,
            ]],
            'closure default, relationship' => ['closureDefaultRelationship', [
                'required' => ['update' => true],
                'requiredConditional' => true,
            ]],
            'closure default, not required' => ['closureDefaultOptional', ['constraints' => ['maxLength' => 5]]],
            'closure default next to sometimes' => ['closureDefaultSometimes', ['constraints' => ['filled' => true]]],
            'rules that throw' => ['defaultRulesThrow', ['requiredConditional' => true]],
        ];
    }

    #[Test]
    #[DataProvider('defaults')]
    public function a_default_decides_what_create_requires(string $name, array $expected)
    {
        $keys = ['required', 'requiredWhen', 'requiredConditional', 'constraints', 'constraintsOnUpdate'];

        $this->assertEquals($expected, array_intersect_key($this->field($this->describe(), $name), array_flip($keys)));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function namedDefaults(): array
    {
        return [
            'closure default' => ['closureDefaultOptional', true],
            'static default of a kind that is not published' => ['relationships.defaultRelationship', true],
            'default of a field that is not described' => ['defaultUndescribed', true],
            'default of a field without an input' => ['defaultWithoutInput', true],
            'default of a field the form can hide' => ['defaultVisibleWhen', true],
            'default of a field whose writability is a guess' => ['defaultWritableThrows', true],
            'published default' => ['defaultRequired', false],
            'empty default' => ['defaultNull', false],
        ];
    }

    #[Test]
    #[DataProvider('namedDefaults')]
    public function the_server_decides_a_create_condition_on_a_default_the_client_does_not_hold(string $reference, bool $serverDecides)
    {
        $this->extend(
            (new Extend\ApiResource(ScratchGroupResource::class))->fields(fn () => [
                Schema\Str::make('dependent')
                    ->requiredWithout([$reference], true)
                    ->writable(),
            ])
        );

        $without = [['rule' => 'without', 'fields' => [str_replace('relationships.', '', $reference)]]];
        $field = $this->field($this->describe(), 'dependent');

        $this->assertSame($serverDecides ? ['update' => $without] : ['create' => $without, 'update' => $without], $field['requiredWhen']);
        $this->assertSame($serverDecides, $field['requiredConditional'] ?? false);
    }

    #[Test]
    public function a_default_is_not_published_when_create_writability_is_a_guess()
    {
        $field = $this->field($this->describe(), 'defaultWritableThrows');

        $this->assertTrue($field['conditional']);
        $this->assertTrue($field['writable']['create']);
        $this->assertArrayNotHasKey('default', $field);
    }

    #[Test]
    public function the_other_create_conditions_of_the_field_stay()
    {
        $this->extend(
            (new Extend\ApiResource(ScratchGroupResource::class))->fields(fn () => [
                Schema\Str::make('dependent')
                    ->requiredOnCreateWithout(['closureDefaultOptional'])
                    ->requiredOnCreateWith(['flavour'])
                    ->writable(),
            ])
        );

        $field = $this->field($this->describe(), 'dependent');

        $this->assertSame(['create' => [['rule' => 'with', 'fields' => ['flavour']]]], $field['requiredWhen']);
        $this->assertTrue($field['requiredConditional'] ?? false);
    }

    #[Test]
    public function an_empty_update_constraint_set_is_an_object_in_the_response()
    {
        $response = $this->send(
            $this->request('GET', '/api/resource-schemas/scratch-groups', ['authenticatedAs' => 1])
        );
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertStringContainsString('"constraintsOnUpdate":{}', $body);
        $this->assertStringNotContainsString('"constraintsOnUpdate":[]', $body);
    }

    #[Test]
    public function the_required_message_explains_filled_unless_filled_has_its_own()
    {
        $descriptor = $this->describe();

        $field = $this->field($descriptor, 'defaultMessage');
        $this->assertSame(['filled' => 'Must not be empty'], $field['constraints']['messages'] ?? null);
        $this->assertSame(['required' => 'Must not be empty'], $field['constraintsOnUpdate']['messages'] ?? null);

        $field = $this->field($descriptor, 'defaultOwnMessage');
        $this->assertSame(['filled' => 'Own filled message'], $field['constraints']['messages'] ?? null);
    }

    #[Test]
    public function create_accepts_what_a_default_makes_optional_but_not_an_empty_value()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->field('namePlural', fn (Schema\Str $field) => $field->default('Defaults'))
                ->field('color', fn (Schema\Str $field) => $field->requiredOnCreateWith(['icon'])->default('#ff0000'))
                ->fields(fn () => [
                    Schema\Str::make('kind')
                        ->default(fn () => 'developer')
                        ->set(fn () => null)
                        ->writable(),
                    Schema\Str::make('secret')
                        ->requiredOnCreateWithout(['kind'])
                        ->set(fn () => null)
                        ->writable(),
                ])
        );

        $descriptor = $this->describe('groups');

        $this->assertArrayNotHasKey('required', $this->field($descriptor, 'namePlural'));
        $this->assertTrue($this->field($descriptor, 'namePlural')['constraints']['filled']);
        $this->assertArrayNotHasKey('requiredWhen', $this->field($descriptor, 'color'));
        $this->assertArrayNotHasKey('requiredWhen', $this->field($descriptor, 'secret'));

        $response = $this->createGroup(['nameSingular' => 'Default', 'icon' => 'fas fa-bolt']);
        $body = (string) $response->getBody();

        $this->assertSame(201, $response->getStatusCode(), $body);

        $attributes = json_decode($body, true)['data']['attributes'];

        $this->assertSame('Defaults', $attributes['namePlural']);
        $this->assertSame('#ff0000', $attributes['color']);

        $response = $this->createGroup(['nameSingular' => 'Default', 'namePlural' => '']);
        $body = (string) $response->getBody();

        $this->assertSame(422, $response->getStatusCode(), $body);
        $this->assertSame('/data/attributes/namePlural', json_decode($body, true)['errors'][0]['source']['pointer']);
    }

    private function createGroup(array $attributes, string $type = 'groups'): ResponseInterface
    {
        return $this->send(
            $this->request('POST', "/api/$type", [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => $type, 'attributes' => $attributes]],
            ])
        );
    }

    /**
     * @param array<string, mixed> $field
     */
    private function assertLeftToServer(array $field): void
    {
        $this->assertTrue($field['requiredConditional'] ?? false, $field['name']);

        foreach (['required', 'requiredWhen', 'constraints', 'constraintsOnUpdate'] as $key) {
            $this->assertArrayNotHasKey($key, $field, $field['name']);
        }
    }

    #[Test]
    public function a_field_with_its_own_deserializer_is_left_to_the_server()
    {
        $code = fn (string $name) => Schema\Str::make($name)
            ->requiredOnCreate()
            ->maxLength(5)
            ->validationMessages(["$name.max" => 'Too long'])
            ->nullable()
            ->default('abc')
            ->column()
            ->set(fn () => null)
            ->writable();

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                $code('raw'),
                $code('trimmed')->deserialize(fn (string $value) => trim($value)),
                Schema\Relationship\ToOne::make('leader')
                    ->type('users')
                    ->required()
                    ->deserialize(fn (mixed $value) => $value)
                    ->writable(),
                Schema\Relationship\ToMany::make('members')
                    ->type('users')
                    ->required()
                    ->deserialize(fn (mixed $value) => $value)
                    ->writable(),
                Schema\DateTime::make('startsAt')
                    ->requiredOnCreate()
                    ->writable(),
            ])
        );

        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $fields = array_column($this->describe('groups')['fields'], null, 'name');

        foreach (['trimmed', 'leader', 'members'] as $name) {
            $this->assertLeftToServer($fields[$name]);
        }

        $this->assertSame(5, $fields['raw']['constraints']['maxLength']);
        $this->assertSame(['create' => true], $fields['startsAt']['required']);

        foreach (['kind', 'writable', 'nullable', 'default', 'ui'] as $key) {
            $this->assertSame($fields['raw'][$key], $fields['trimmed'][$key], $key);
        }

        $this->assertSame(['users'], $fields['leader']['relationship']['types']);
        $this->assertFalse($log->hasWarningRecords());
    }

    #[Test]
    public function create_validates_what_a_deserializer_returns()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => array_map(
                fn (Schema\Str $field) => $field->maxLength(5)->set(fn () => null)->writable(),
                [Schema\Str::make('raw'), Schema\Str::make('trimmed')->deserialize(fn (string $value) => trim($value))]
            ))
        );

        $names = ['nameSingular' => 'Tester', 'namePlural' => 'Testers'];

        $this->assertSame(422, $this->createGroup($names + ['raw' => '  abc  '])->getStatusCode());
        $this->assertSame(201, $this->createGroup($names + ['trimmed' => '  abc  '])->getStatusCode());
    }

    /**
     * @return array<string, array{Schema\Attribute, mixed}>
     */
    public static function fieldsNeverEqualToAListedValue(): array
    {
        return [
            'date' => [Schema\Date::make('kind'), '2026-01-01'],
            'date-time' => [Schema\DateTime::make('kind'), '2026-01-01T00:00:00+00:00'],
            'array' => [Schema\Arr::make('kind'), ['2026-01-01']],
        ];
    }

    #[Test]
    #[DataProvider('fieldsNeverEqualToAListedValue')]
    public function a_condition_on_a_value_the_server_never_finds_equal_is_left_to_the_server(Schema\Attribute $kind, mixed $value)
    {
        $listed = is_array($value) ? $value[0] : $value;
        $dependent = fn (string $name, string $rule) => Schema\Str::make($name)->rule($rule)->set(fn () => null)->writable();

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                $kind->set(fn () => null)->writable(),
                $dependent('ifEqual', "required_if:kind,$listed"),
                $dependent('unlessEqual', "required_unless:kind,$listed"),
                $dependent('withKind', 'required_with:kind'),
            ])
        );

        $fields = array_column($this->describe('groups')['fields'], null, 'name');

        $this->assertLeftToServer($fields['ifEqual']);
        $this->assertLeftToServer($fields['unlessEqual']);

        $condition = [['rule' => 'with', 'fields' => ['kind']]];
        $this->assertSame(['create' => $condition, 'update' => $condition], $fields['withKind']['requiredWhen']);

        $response = $this->createGroup(['nameSingular' => 'Tester', 'namePlural' => 'Testers', 'kind' => $value]);
        $body = (string) $response->getBody();

        $this->assertSame(422, $response->getStatusCode(), $body);
        $this->assertSame(
            ['/data/attributes/unlessEqual', '/data/attributes/withKind'],
            array_column(array_column(json_decode($body, true)['errors'], 'source'), 'pointer')
        );
    }

    #[Test]
    public function the_size_of_an_array_is_its_number_of_items()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                Schema\Arr::make('codes')
                    ->rule('max:2')
                    ->set(fn () => null)
                    ->writable(),
            ])
        );

        $field = $this->field($this->describe('groups'), 'codes');

        $this->assertSame('array', $field['kind']);
        $this->assertSame(['maxItems' => 2], $field['constraints']);

        $names = ['nameSingular' => 'Tester', 'namePlural' => 'Testers'];

        $this->assertSame(201, $this->createGroup($names + ['codes' => ['abc', 'def']])->getStatusCode());

        $response = $this->createGroup($names + ['codes' => ['a', 'b', 'c']]);
        $body = (string) $response->getBody();

        $this->assertSame(422, $response->getStatusCode(), $body);
        $this->assertSame('/data/attributes/codes', json_decode($body, true)['errors'][0]['source']['pointer']);
    }

    #[Test]
    public function a_type_that_deserializes_in_its_own_way_is_left_to_the_server()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                Schema\Str::make('code')
                    ->type(ScratchLowercaseType::make())
                    ->in(['abc'])
                    ->set(fn () => null)
                    ->writable(),
                Schema\Str::make('inherited')
                    ->type(ScratchInheritingType::make())
                    ->in(['abc'])
                    ->writable(),
            ])
        );

        $fields = array_column($this->describe('groups')['fields'], null, 'name');

        $this->assertLeftToServer($fields['code']);
        $this->assertSame(['enum' => ['abc']], $fields['inherited']['constraints'] ?? null);

        $response = $this->createGroup(['nameSingular' => 'Tester', 'namePlural' => 'Testers', 'code' => 'ABC']);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function rule_when_leaves_it_to_the_server_whether_a_field_may_be_empty()
    {
        $nullableByWhen = fn (Schema\Str $field) => $field->rule(fn () => Rule::when(true, ['nullable']));
        $optional = fn (string $name) => Schema\Str::make($name)->rule('sometimes')->set(fn () => null)->writable();
        $default = fn (string $name) => Schema\Str::make($name)->default('x')->set(fn () => null)->writable();

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                $optional('plainOptional'),
                $default('plainDefault'),
                $nullableByWhen($optional('whenOptional')),
                $nullableByWhen($default('whenDefault')),
                $nullableByWhen($default('whenDefaultOnCreate'))->writableOnCreate(),
            ])
        );

        $fields = array_column($this->describe('groups')['fields'], null, 'name');
        $names = ['nameSingular' => 'Tester', 'namePlural' => 'Testers'];

        foreach (['plainOptional', 'plainDefault'] as $name) {
            $this->assertArrayNotHasKey('requiredConditional', $fields[$name], $name);
            $this->assertSame(422, $this->createGroup($names + [$name => null])->getStatusCode(), $name);
        }

        foreach (['whenOptional', 'whenDefault', 'whenDefaultOnCreate'] as $name) {
            $this->assertTrue($fields[$name]['requiredConditional'] ?? false, $name);
            $this->assertArrayNotHasKey('nullable', $fields[$name], $name);
            $this->assertSame(201, $this->createGroup($names + [$name => null])->getStatusCode(), $name);
        }
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function conditionsOnDeserializedFields(): array
    {
        return [
            'writable' => ['kind', []],
            'relationship' => ['relationships.leader', []],
            'writable on create only' => ['createKind', ['update']],
            // Nobody can send it, so there is nothing to deserialize.
            'not writable' => ['lockedKind', ['create', 'update']],
            // Create fills in the default and deserializes that.
            'not writable, with an empty default' => ['lockedDefaultKind', ['update']],
            'without a deserializer' => ['plainKind', ['create', 'update']],
        ];
    }

    /**
     * @param list<string> $keptModes
     */
    #[Test]
    #[DataProvider('conditionsOnDeserializedFields')]
    public function a_condition_on_a_field_the_server_deserializes_is_left_to_the_server(string $reference, array $keptModes)
    {
        $kind = fn (string $name) => Schema\Str::make($name)
            ->hidden()
            ->deserialize(fn (?string $value) => $value === 'none' ? null : $value);

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                $kind('kind')->writable(),
                $kind('createKind')->writableOnCreate(),
                $kind('lockedKind'),
                $kind('lockedDefaultKind')->default(''),
                Schema\Str::make('plainKind')->writable(),
                Schema\Relationship\ToOne::make('leader')
                    ->type('users')
                    ->deserialize(fn (mixed $value) => $value)
                    ->writable(),
                Schema\Str::make('secret')
                    ->requiredWith([$reference], true)
                    ->requiredWith(['color'], true)
                    ->writable(),
            ])
        );

        $secret = $this->field($this->describe('groups'), 'secret');
        $color = ['rule' => 'with', 'fields' => ['color']];
        $condition = ['rule' => 'with', 'fields' => [str_replace('relationships.', '', $reference)]];

        foreach (['create', 'update'] as $mode) {
            $this->assertSame(
                in_array($mode, $keptModes, true) ? [$condition, $color] : [$color],
                $secret['requiredWhen'][$mode],
                $mode
            );
        }

        $this->assertSame(count($keptModes) < 2, $secret['requiredConditional'] ?? false);
    }

    #[Test]
    public function the_server_checks_a_condition_against_the_deserialized_value()
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))->fields(fn () => [
                Schema\Str::make('kind')
                    ->deserialize(fn (string $value) => $value === 'none' ? null : $value)
                    ->nullable()
                    ->set(fn () => null)
                    ->writable(),
                Schema\Str::make('secret')
                    ->requiredWith(['kind'], true)
                    ->set(fn () => null)
                    ->writable(),
            ])
        );

        $secret = $this->field($this->describe('groups'), 'secret');

        $this->assertArrayNotHasKey('requiredWhen', $secret);
        $this->assertTrue($secret['requiredConditional']);

        $names = ['nameSingular' => 'Tester', 'namePlural' => 'Testers'];

        $this->assertSame(422, $this->createGroup($names + ['kind' => 'developer'])->getStatusCode());

        $response = $this->createGroup($names + ['kind' => 'none']);
        $body = (string) $response->getBody();

        $this->assertSame(201, $response->getStatusCode(), $body);

        $id = json_decode($body, true)['data']['id'];
        $response = $this->send(
            $this->request('PATCH', "/api/groups/$id", [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'groups', 'id' => $id, 'attributes' => ['kind' => 'none']]],
            ])
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_resource_that_changes_its_data_before_validation_is_left_to_the_server()
    {
        $fields = array_column($this->describe('scratch-mutating-groups')['fields'], null, 'name');
        $writable = array_filter($fields, fn (array $field) => isset($field['writable']));

        $this->assertArrayHasKey('nameSingular', $writable);
        $this->assertArrayHasKey('code', $writable);
        array_map($this->assertLeftToServer(...), $writable);

        $this->assertSame(['create' => true], $this->field($this->describe('groups'), 'nameSingular')['required']);

        // The raw value is not in the list; the one the resource makes of it is.
        $response = $this->createGroup(
            ['nameSingular' => 'Tester', 'namePlural' => 'Testers', 'code' => 'ABC'],
            'scratch-mutating-groups'
        );

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function regex_flags_are_reported_as_pattern_flags()
    {
        $this->assertSame(
            ['pattern' => '^[a-z]+(?=\n?$)', 'patternFlags' => 'i'],
            $this->field($this->describe(), 'slug')['constraints']
        );
    }

    #[Test]
    public function a_conditional_required_rule_is_described_as_required_when()
    {
        $field = $this->field($this->describe(), 'partner');

        $this->assertArrayNotHasKey('required', $field);
        $this->assertSame([
            'create' => [['rule' => 'with', 'fields' => ['flavour']]],
            'update' => [['rule' => 'with', 'fields' => ['flavour']]],
        ], $field['requiredWhen'] ?? null);
        $this->assertSame(['create' => true], $this->field($this->describe(), 'mandatory')['required']);
        $this->assertArrayNotHasKey('requiredWhen', $this->field($this->describe(), 'mandatory'));
    }

    #[Test]
    public function required_on_update_is_required_on_update_only()
    {
        $this->assertSame(['update' => true], $this->field($this->describe(), 'mandatoryOnUpdate')['required'] ?? null);
    }

    #[Test]
    public function conditions_are_collected_per_write_mode()
    {
        $field = $this->field($this->describe(), 'perMode');

        $this->assertArrayNotHasKey('required', $field);
        $this->assertSame([
            'create' => [['rule' => 'without', 'fields' => ['flavour']]],
            'update' => [['rule' => 'with', 'fields' => ['rank']]],
        ], $field['requiredWhen'] ?? null);
    }

    #[Test]
    public function several_conditions_are_listed_in_order()
    {
        $this->assertSame([
            ['rule' => 'if', 'fields' => ['flavour'], 'values' => ['a', 'b']],
            ['rule' => 'withoutAll', 'fields' => ['rank', 'slug']],
        ], $this->field($this->describe(), 'multiple')['requiredWhen']['create'] ?? null);
    }

    #[Test]
    public function a_mode_in_which_the_field_is_not_writable_has_no_conditions()
    {
        $this->assertSame(
            ['create' => [['rule' => 'without', 'fields' => ['flavour']]]],
            $this->field($this->describe(), 'createOnlyConditional')['requiredWhen'] ?? null
        );
    }

    #[Test]
    public function a_required_rule_that_cannot_be_described_leaves_the_decision_to_the_server()
    {
        $descriptor = $this->describe();

        foreach (['requiredByClosure', 'requiredNextToExclude'] as $name) {
            $field = $this->field($descriptor, $name);

            $this->assertTrue($field['requiredConditional'] ?? false, $name);
            $this->assertArrayNotHasKey('required', $field, $name);
            $this->assertArrayNotHasKey('requiredWhen', $field, $name);
        }

        $this->assertArrayNotHasKey('requiredConditional', $this->field($descriptor, 'partner'));
    }

    #[Test]
    public function a_nullable_rule_makes_the_field_nullable()
    {
        $field = $this->field($this->describe(), 'nullableByRule');

        $this->assertTrue($field['nullable'] ?? false);
        $this->assertSame(['filled' => true], $field['constraints'] ?? null);
        $this->assertTrue($this->field($this->describe(), 'nullableCapital')['nullable'] ?? false);
    }

    #[Test]
    public function a_relationship_without_collections_does_not_fatal()
    {
        $field = $this->field($this->describe(), 'untyped');

        $this->assertSame('toOne', $field['kind']);
        $this->assertSame(['types' => []], $field['relationship']);
    }

    #[Test]
    public function a_ui_label_that_is_a_translation_key_is_translated()
    {
        $field = $this->field($this->describe(), 'labelKey');

        $this->assertSame('Joined', $field['label']);
        $this->assertSame(['column' => true], $field['ui']);
    }

    #[Test]
    public function a_ui_label_that_is_not_a_translation_key_is_used_literally()
    {
        $field = $this->field($this->describe(), 'labelLiteral');

        $this->assertSame('Custom label', $field['label']);
        $this->assertArrayNotHasKey('ui', $field);
    }

    #[Test]
    public function a_description_is_never_the_label()
    {
        $descriptor = $this->describe();

        $this->assertSame('Described', $this->field($descriptor, 'described')['label']);
        $this->assertSame('Described literal', $this->field($descriptor, 'describedLiteral')['label']);
    }

    #[Test]
    public function the_conventional_resource_key_is_the_label_when_it_exists()
    {
        $file = sys_get_temp_dir().'/flarum-describe-'.uniqid().'.yml';
        file_put_contents($file, "core:\n  admin:\n    resource:\n      scratch-groups:\n        join_time: Joined at\n");

        try {
            $this->app()->getContainer()->make(LocaleManager::class)->addTranslations('en', $file);

            $this->assertSame('Joined at', $this->field($this->describe(), 'joinTime')['label']);
        } finally {
            @unlink($file);
        }
    }

    #[Test]
    public function the_humanised_name_is_the_label_otherwise()
    {
        $descriptor = $this->describe();

        $this->assertSame('Join time', $this->field($descriptor, 'joinTime')['label']);
        $this->assertSame('Plain', $this->field($descriptor, 'plain')['label']);
    }

    #[Test]
    public function every_field_has_a_label()
    {
        foreach ($this->describe()['fields'] as $field) {
            $this->assertIsString($field['label'] ?? null, "Field [{$field['name']}] has no label.");
            $this->assertNotSame('', $field['label']);
        }
    }

    #[Test]
    public function new_model_is_not_called_for_a_guest()
    {
        $this->describe('scratch-recording-groups', new Guest);

        $this->assertSame(0, ScratchRecordingGroupResource::$newModelCalls);
    }

    #[Test]
    public function new_model_is_called_for_an_authenticated_actor()
    {
        $this->describe('scratch-recording-groups');

        $this->assertGreaterThan(0, ScratchRecordingGroupResource::$newModelCalls);
    }

    #[Test]
    public function the_create_capability_is_checked_without_a_model()
    {
        $this->assertTrue($this->describe('scratch-recording-groups')['capabilities']['create']);
    }

    #[Test]
    public function a_resource_with_a_delete_endpoint_has_the_delete_capability()
    {
        $this->assertTrue($this->describe('scratch-deletable-groups')['capabilities']['delete']);
    }

    #[Test]
    public function a_resource_without_a_delete_endpoint_has_no_delete_capability()
    {
        $this->assertArrayNotHasKey('delete', $this->describe()['capabilities']);
    }

    #[Test]
    public function a_guest_has_no_delete_capability()
    {
        $this->assertArrayNotHasKey('delete', $this->describe('scratch-deletable-groups', new Guest)['capabilities']);
    }

    #[Test]
    public function update_writability_is_left_out_when_the_update_endpoint_refuses_the_actor()
    {
        $descriptor = $this->describe('scratch-update-refused-groups');

        $this->assertSame(['create' => true], $this->field($descriptor, 'flavour')['writable']);
        $this->assertArrayNotHasKey('required', $this->field($descriptor, 'mandatoryOnUpdate'));

        foreach ($descriptor['fields'] as $field) {
            $this->assertArrayNotHasKey('update', $field['writable'] ?? [], $field['name']);
        }
    }

    #[Test]
    public function update_writability_stays_when_a_row_ability_can_still_allow_the_edit()
    {
        $descriptor = $this->describe('scratch-row-editable-groups');

        $this->assertSame('canEdit', $descriptor['rowAbilities']['edit']);
        $this->assertSame(['create' => true, 'update' => true], $this->field($descriptor, 'flavour')['writable']);
        $this->assertSame(['update' => true], $this->field($descriptor, 'mandatoryOnUpdate')['required']);
    }

    #[Test]
    public function update_writability_is_left_out_without_an_update_endpoint()
    {
        $descriptor = $this->describe('scratch-locked-groups');

        $this->assertSame(['create' => true], $this->field($descriptor, 'flavour')['writable']);

        foreach ($descriptor['fields'] as $field) {
            $this->assertArrayNotHasKey('update', $field['writable'] ?? [], $field['name']);
        }
    }

    #[Test]
    public function every_top_level_key_is_listed_in_keys()
    {
        $descriptor = $this->describe('scratch-full-users');

        $this->assertSame([], array_diff(array_keys($descriptor), ResourceDescriber::KEYS));
        // The scratch resource produces every optional key, so nothing in KEYS is stale either.
        $this->assertSame([], array_diff(ResourceDescriber::KEYS, array_keys($descriptor)));
    }

    #[Test]
    public function every_top_level_key_reaches_the_http_response()
    {
        $response = $this->send(
            $this->request('GET', '/api/resource-schemas/scratch-full-users', ['authenticatedAs' => 1])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $attributes = json_decode($body, true)['data']['attributes'];

        foreach (ResourceDescriber::KEYS as $key) {
            $this->assertArrayHasKey($key, $attributes, "[$key] is missing from the response.");
        }

        $this->assertSame('-joinedAt', $attributes['defaultSort']);
        $this->assertSame(['defaultLimit' => 10, 'maxLimit' => 30], $attributes['pagination']);
    }

    #[Test]
    public function can_describe_follows_the_list_and_create_capabilities()
    {
        /** @var JsonApi $api */
        $api = $this->app()->getContainer()->make(JsonApi::class);
        $describer = $this->app()->getContainer()->make(ResourceDescriber::class);

        $this->assertTrue($describer->canDescribe($api->getResource('scratch-groups'), User::find(1), new ServerRequest));
        // Only creatable without a model: the create capability alone admits.
        $this->assertTrue($describer->canDescribe($api->getResource('scratch-locked-groups'), User::find(1), new ServerRequest));
        $this->assertFalse($describer->canDescribe($api->getResource('scratch-closed-groups'), User::find(1), new ServerRequest));
        // Not opted in.
        $this->assertFalse($describer->canDescribe($api->getResource('posts'), User::find(1), new ServerRequest));
    }

    private function assertNoNull(array $value, string $path = ''): void
    {
        foreach ($value as $key => $item) {
            $this->assertNotNull($item, "A null value was emitted at [$path.$key].");

            if (is_array($item)) {
                $this->assertNoNull($item, "$path.$key");
            }
        }
    }

    private function assertNoVisibleTrue(array $value): void
    {
        foreach ($value as $key => $item) {
            $this->assertFalse($key === 'visible' && $item === true, 'A visible:true key was emitted.');

            if (is_array($item)) {
                $this->assertNoVisibleTrue($item);
            }
        }
    }
}

class ScratchProtectedConditionRule implements ValidationRule
{
    protected $condition = 'not a closure';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
    }
}

class ScratchThrowingFieldDescriber extends FieldDescriber
{
    protected function constraints(array $rules, string $kind): array
    {
        if (in_array('required', $rules, true)) {
            throw new RuntimeException('cannot inspect');
        }

        return parent::constraints($rules, $kind);
    }
}

/**
 * @extends AbstractDatabaseResource<Group>
 */
class ScratchGroupResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'scratch-groups';
    }

    public function model(): string
    {
        return Group::class;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make(),
            Endpoint\Update::make(),
            Endpoint\Show::make(),
            Endpoint\Index::make(),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('visibleThrows')
                ->visible(fn () => throw new RuntimeException('row dependent')),
            Schema\Str::make('writableThrows')
                ->writable(fn () => throw new RuntimeException('row dependent')),
            Schema\Str::make('createOnly')
                ->writableOnCreate(),
            Schema\Str::make('flavour')
                ->in(['a', 'b'])
                ->writable(),
            Schema\Str::make('secret')
                ->hidden()
                ->writableOnCreate(),
            Schema\Integer::make('plain'),
            Schema\Str::make('describeOnly')
                ->writable(fn ($model, Context $context) => $context instanceof DescribeContext && $context->mode() === 'update'),
            Schema\Str::make('existingOnly')
                ->writable(fn (Group $group) => $group->exists),
            Schema\Str::make('visibleThrowsWritable')
                ->visible(fn () => throw new RuntimeException('row dependent'))
                ->writable(),
            Schema\Str::make('showThrowsIndexVisible')
                // Called with ($model, $context) when there is a model (show), ($context) otherwise (index).
                ->visible(fn (...$args) => end($args) instanceof DescribeContext && end($args)->mode() === 'show'
                    ? throw new RuntimeException('row dependent')
                    : true),
            Schema\Integer::make('rank')
                ->min(1)
                ->max(9)
                ->writable(),
            Schema\Str::make('website')
                ->rule('url')
                ->writable(),
            Schema\Str::make('slug')
                ->regex('/^[a-z]+$/i')
                ->writable(),
            Schema\Str::make('partner')
                ->requiredWith(['flavour'], true)
                ->writable(),
            Schema\Str::make('mandatory')
                ->requiredOnCreate()
                ->writable(),
            Schema\Str::make('customCondition')
                ->rule(fn () => new ScratchProtectedConditionRule)
                ->maxLength(20)
                ->writable(),
            Schema\Str::make('mandatoryOnUpdate')
                ->requiredOnUpdate()
                ->writable(),
            Schema\Str::make('perMode')
                ->requiredOnCreateWithout(['flavour'])
                ->requiredOnUpdateWith(['rank'])
                ->writable(),
            Schema\Str::make('multiple')
                ->rule('required_if:flavour,a,b')
                ->rule('required_without_all:rank,slug')
                ->writable(),
            Schema\Str::make('createOnlyConditional')
                ->requiredWithout(['flavour'], true)
                ->writableOnCreate(),
            Schema\Str::make('requiredByClosure')
                ->rule(fn () => Rule::requiredIf(fn () => true))
                ->writable(),
            Schema\Str::make('requiredNextToExclude')
                ->rule('exclude_if:flavour,a')
                ->required()
                ->writable(),
            Schema\Str::make('nullableByRule')
                ->rule('nullable')
                ->rule('filled')
                ->writable(),
            Schema\Str::make('nullableCapital')
                ->rule('Nullable')
                ->writable(),
            Schema\Str::make('actorConditional')
                ->rule('max:50')
                ->rule('max:5', fn (Context $context) => $context->getActor()->id !== 1)
                ->rule('regex:/^a/', fn (Context $context) => $context->getActor()->id !== 1)
                ->writable(),
            Schema\Str::make('enumByClosure')
                ->rule(fn () => Rule::enum(InferenceColour::class)->except(InferenceColour::Blue))
                ->writable(),
            Schema\Str::make('inObject')
                ->rules([Rule::in(['x', 'y'])], true, false)
                ->writable(),
            Schema\Str::make('notInObject')
                ->rules([Rule::notIn(['z'])], true, false)
                ->writable(),
            Schema\Str::make('perModeConstraint')
                ->rule('max:10', fn (Context $context) => $context->creating())
                ->rule('max:20', fn (Context $context) => $context->updating())
                ->writable(),
            Schema\Str::make('updateOnlyConstraint')
                ->rule('max:10', fn (Context $context) => $context->creating())
                ->rule('max:20', fn (Context $context) => $context->updating())
                ->writableOnUpdate(),
            Schema\Number::make('ratio')
                ->type(Type\Number::make()->minimum(0, true)->maximum(1, true)->multipleOf(0.25))
                ->writable(),
            Schema\Str::make('conditionThrows')
                ->required()
                ->rule('max:5')
                ->rule('sometimes', fn () => throw new RuntimeException('row dependent'))
                ->writable(),
            Schema\Str::make('sometimesRequired')
                ->rule('sometimes')
                ->required()
                ->writable(),
            UntypedRelationship::make('untyped'),
            Schema\Str::make('defaultRequired')
                ->required()
                ->default('x')
                ->writable(),
            Schema\Boolean::make('defaultFalse')
                ->required()
                ->default(false)
                ->writable(),
            Schema\Str::make('defaultRequiredWhen')
                ->requiredWithout(['flavour'], true)
                ->default('x')
                ->writable(),
            Schema\Str::make('defaultRequiredByClosure')
                ->rule(fn () => Rule::requiredIf(fn () => true), fn (Context $context) => $context->creating())
                ->default('x')
                ->writable(),
            Schema\Relationship\ToOne::make('defaultRelationship')
                ->type('groups')
                ->required()
                ->default(['data' => ['type' => 'groups', 'id' => '1']])
                ->writable(),
            Schema\Relationship\ToOne::make('defaultNullRelationship')
                ->type('groups')
                ->required()
                ->default(['data' => null])
                ->writable(),
            Schema\Relationship\ToMany::make('defaultEmptyRelationship')
                ->type('groups')
                ->required()
                ->default(['data' => []])
                ->writable(),
            Schema\Str::make('defaultWithoutInput')
                ->default('x')
                ->ui(['widget' => 'hidden'])
                ->writable(),
            Schema\Str::make('defaultVisibleWhen')
                ->default('x')
                ->ui(['visibleWhen' => 'with:flavour'])
                ->writable(),
            Schema\Str::make('defaultWritableThrows')
                ->default('x')
                ->writable(fn () => throw new RuntimeException('row dependent')),
            Schema\Str::make('defaultUndescribed')
                ->hidden()
                ->default('x'),
            Schema\Str::make('defaultNull')
                ->required()
                ->default(null)
                ->writable(),
            Schema\Str::make('defaultBlank')
                ->required()
                ->default(' ')
                ->writable(),
            Schema\Arr::make('defaultEmptyArray')
                ->required()
                ->default([])
                ->writable(),
            Schema\Str::make('defaultNullRequiredWhen')
                ->requiredWithout(['flavour'], true)
                ->default(null)
                ->writable(),
            Schema\Str::make('closureDefaultRequired')
                ->required()
                ->default(fn () => throw new RuntimeException('evaluated'))
                ->writable(),
            Schema\Str::make('closureDefaultRequiredWhen')
                ->requiredWithout(['flavour'], true)
                ->default(fn () => throw new RuntimeException('evaluated'))
                ->writable(),
            Schema\Relationship\ToOne::make('closureDefaultRelationship')
                ->type('groups')
                ->required()
                ->default(fn () => throw new RuntimeException('evaluated'))
                ->writable(),
            Schema\Str::make('closureDefaultOptional')
                ->maxLength(5)
                ->default(fn () => throw new RuntimeException('evaluated'))
                ->writable(),
            Schema\Str::make('closureDefaultSometimes')
                ->rule('sometimes')
                ->required()
                ->default(fn () => throw new RuntimeException('evaluated'))
                ->writable(),
            Schema\Str::make('defaultRulesThrow')
                ->rule(fn () => throw new RuntimeException('row dependent'))
                ->default('x')
                ->writable(),
            Schema\Str::make('defaultMessage')
                ->required()
                ->default('x')
                ->validationMessages(['defaultMessage.required' => 'Must not be empty'])
                ->writable(),
            Schema\Str::make('defaultOwnMessage')
                ->required()
                ->rule('filled')
                ->default('x')
                ->validationMessages([
                    'defaultOwnMessage.required' => 'Must not be empty',
                    'defaultOwnMessage.filled' => 'Own filled message',
                ])
                ->writable(),
            Schema\Str::make('labelKey')
                ->ui(['label' => 'core.admin.users.grid.columns.join_time.title', 'column' => true]),
            Schema\Str::make('labelLiteral')
                ->ui(['label' => 'Custom label']),
            Schema\Str::make('described')
                ->description('core.admin.users.grid.columns.display_name.title'),
            Schema\Str::make('describedLiteral')
                ->description('Free text, not a key'),
            Schema\DateTime::make('joinTime'),
        ];
    }
}

class ScratchLowercaseType extends Type\Str
{
    public function deserialize(mixed $value): mixed
    {
        return strtolower($value);
    }
}

class ScratchInheritingType extends Type\Str
{
}

class ScratchMutatingGroupResource extends GroupResource
{
    public function type(): string
    {
        return 'scratch-mutating-groups';
    }

    public function fields(): array
    {
        return [
            ...parent::fields(),
            Schema\Str::make('code')
                ->in(['abc'])
                ->set(fn () => null)
                ->writable(),
        ];
    }

    public function mutateDataBeforeValidation(\Tobyz\JsonApiServer\Context $context, array $data): array
    {
        if (isset($data['attributes']['code'])) {
            $data['attributes']['code'] = strtolower($data['attributes']['code']);
        }

        return $data;
    }
}

enum InferenceColour: string
{
    case Red = 'r';
    case Green = 'g';
    case Blue = 'b';
}

/**
 * A relationship whose `$collections` is never initialised.
 */
class UntypedRelationship extends Relationship
{
}

class ScratchDeletableGroupResource extends ScratchGroupResource
{
    public function type(): string
    {
        return 'scratch-deletable-groups';
    }

    public function endpoints(): array
    {
        return [...parent::endpoints(), Endpoint\Delete::make()];
    }
}

class ScratchRecordingGroupResource extends ScratchGroupResource
{
    public static int $newModelCalls = 0;

    public function type(): string
    {
        return 'scratch-recording-groups';
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                // Type-level check: the create capability must be evaluated without a model.
                ->visible(fn (Context $context) => $context->model === null),
            Endpoint\Update::make(),
            Endpoint\Show::make(),
            Endpoint\Index::make(),
        ];
    }

    public function newModel(\Tobyz\JsonApiServer\Context $context): object
    {
        static::$newModelCalls++;

        return parent::newModel($context);
    }
}

/**
 * Produces every top-level key in {@see ResourceDescriber::KEYS}.
 *
 * @extends AbstractDatabaseResource<User>
 */
class ScratchFullUserResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'scratch-full-users';
    }

    public function model(): string
    {
        return User::class;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make(),
            Endpoint\Show::make(),
            Endpoint\Delete::make(),
            Endpoint\Index::make()
                ->defaultSort('-joinedAt')
                ->paginate(10, 30),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('username'),
            Schema\Boolean::make('canEdit')
                ->get(fn () => true),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('joinedAt'),
        ];
    }
}

class ScratchLockedGroupResource extends ScratchGroupResource
{
    public function type(): string
    {
        return 'scratch-locked-groups';
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->visible(fn (Context $context) => $context->model === null),
            Endpoint\Index::make()
                ->visible(false),
        ];
    }
}

class ScratchUpdateRefusedGroupResource extends ScratchGroupResource
{
    public function type(): string
    {
        return 'scratch-update-refused-groups';
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make(),
            Endpoint\Update::make()
                ->visible(false),
            Endpoint\Show::make(),
            Endpoint\Index::make(),
        ];
    }
}

class ScratchRowEditableGroupResource extends ScratchUpdateRefusedGroupResource
{
    public function type(): string
    {
        return 'scratch-row-editable-groups';
    }

    public function fields(): array
    {
        return [
            ...parent::fields(),
            Schema\Boolean::make('canEdit')
                ->get(fn () => true),
        ];
    }
}

class ScratchClosedGroupResource extends ScratchGroupResource
{
    public function type(): string
    {
        return 'scratch-closed-groups';
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->visible(false),
            Endpoint\Index::make()
                ->visible(fn () => throw new RuntimeException('fails closed')),
            Endpoint\Show::make(),
        ];
    }
}

class ScratchRequestRecordingGroupResource extends ScratchGroupResource
{
    /** @var list<array{query: array, body: mixed, route: mixed, actor: int|null}> */
    public static array $seen = [];

    public function type(): string
    {
        return 'scratch-request-recording-groups';
    }

    public function fields(): array
    {
        return [
            ...parent::fields(),
            Schema\Str::make('requestProbe')
                ->visible(function (Context $context) {
                    static::$seen[] = [
                        'query' => $context->request->getQueryParams(),
                        'body' => $context->request->getParsedBody(),
                        'route' => $context->request->getAttribute('routeParameters'),
                        'actor' => \Flarum\Http\RequestUtil::getActor($context->request)->id,
                    ];

                    return true;
                }),
        ];
    }
}
