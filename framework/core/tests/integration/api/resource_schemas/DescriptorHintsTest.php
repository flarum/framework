<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Flarum\Api\Context;
use Flarum\Api\Describe\ResourceDescriber;
use Flarum\Api\Endpoint;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Group\Filter\GroupSearcher;
use Flarum\Group\Group;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Search\Filter\DescribesFilter;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Laminas\Diactoros\ServerRequest;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use Tobyz\JsonApiServer\Schema\Type;

class DescriptorHintsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            new Extend\Locales(__DIR__.'/fixtures/locale'),
            (new Extend\ApiResource(ScratchHintedResource::class))->describable(),
            (new Extend\ApiResource(ScratchModeratedResource::class))
                ->describable()
                ->rowAbilities(['edit' => 'canModerate', 'delete' => null]),
            (new Extend\ApiResource(ScratchConditionalResource::class))->describable(),
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addFilter(GroupSearcher::class, ScratchColourFilter::class)
                ->addFilter(GroupSearcher::class, ScratchConventionFilter::class)
                ->addFilter(GroupSearcher::class, ScratchLevelFilter::class)
                ->addFilter(GroupSearcher::class, ScratchCaseFilter::class)
                ->addFilter(GroupSearcher::class, ScratchUnlabelledThingFilter::class),
        );
    }

    private function describe(string $type = 'scratch-hinted'): array
    {
        $api = $this->app()->getContainer()->make(JsonApi::class);

        return $this->app()->getContainer()->make(ResourceDescriber::class)->describe(
            $api->getResource($type),
            User::find(1),
            new ServerRequest
        );
    }

    private function requestDescriptor(string $type): array
    {
        $response = $this->send($this->request('GET', "/api/resource-schemas/$type", ['authenticatedAs' => 1]));
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true)['data']['attributes'];
    }

    private function field(array $descriptor, string $name): array
    {
        return array_column($descriptor['fields'], null, 'name')[$name];
    }

    private function filter(array $descriptor, string $key): array
    {
        return array_column($descriptor['filters'], null, 'key')[$key];
    }

    #[Test]
    public function the_type_label_is_translated_by_convention()
    {
        $this->assertSame(['one' => 'Hinted thing', 'other' => 'Hinted things'], $this->describe()['label']);
    }

    #[Test]
    public function the_type_label_falls_back_to_the_humanised_type()
    {
        $this->assertSame(['one' => 'Scratch moderated', 'other' => 'Scratch moderated'], $this->describe('scratch-moderated')['label']);
    }

    #[Test]
    public function row_abilities_are_inferred_from_can_edit_and_can_delete()
    {
        $this->assertSame(['edit' => 'canEdit', 'delete' => 'canDelete'], $this->describe()['rowAbilities']);
    }

    #[Test]
    public function row_abilities_can_be_overridden_and_removed_by_the_extender()
    {
        $this->assertSame(['edit' => 'canModerate'], $this->describe('scratch-moderated')['rowAbilities']);
    }

    #[Test]
    public function enum_values_with_a_translation_get_a_label()
    {
        $colour = $this->field($this->describe(), 'colour');

        $this->assertSame(['r', 'g', 'b'], $colour['constraints']['enum']);
        // `b` has no translation.
        $this->assertSame(['r' => 'Red', 'g' => 'Green'], $colour['enumLabels']);
    }

    #[Test]
    public function the_values_a_type_lists_get_labels_but_are_no_constraint()
    {
        $descriptor = $this->describe();

        foreach (['typedReadOnly', 'typedWritable', 'typedItems', 'typedCases'] as $name) {
            $field = $this->field($descriptor, $name);

            $this->assertSame(['r' => 'Red'], $field['enumLabels'] ?? null, $name);
            $this->assertArrayNotHasKey('constraints', $field, $name);
            $this->assertStringNotContainsString('untranslated', json_encode($field), $name);
        }
    }

    #[Test]
    public function a_type_may_list_values_that_cannot_be_labelled()
    {
        $this->assertArrayNotHasKey('enumLabels', $this->field($this->describe(), 'typedPureCases'));
    }

    #[Test]
    public function the_values_a_type_lists_get_no_labels_when_the_actor_cannot_see_the_field()
    {
        $this->assertArrayNotHasKey('enumLabels', $this->field($this->describe(), 'typedUnseen'));
    }

    #[Test]
    public function the_values_of_a_rule_get_no_labels_when_the_server_checks_a_changed_value()
    {
        $this->assertArrayNotHasKey('enumLabels', $this->field($this->describe(), 'deserialized'));
    }

    #[Test]
    public function custom_messages_are_keyed_by_the_constraint_they_explain()
    {
        $code = $this->field($this->describe(), 'code');

        $this->assertSame([
            'pattern' => 'The code must be lowercase letters.',
            'maxLength' => 'Too long',
            'required' => 'Need a code',
        ], $code['constraints']['messages']);
    }

    #[Test]
    public function message_placeholders_are_filled_and_unresolvable_messages_are_dropped()
    {
        $field = $this->field($this->describe(), 'placeholderMessage');

        $this->assertSame([
            'minLength' => 'Placeholder message must be 4 long (4-4).',
            'maxLength' => 'Placeholder message must be 4 long (4-4).',
            'enum' => 'Pick one of abcd, wxyz for placeholder message.',
            'required' => 'Needed when colour is set.',
        ], $field['constraints']['messages']);
    }

    #[Test]
    public function messages_follow_the_rules_of_each_mode()
    {
        $perMode = $this->field($this->describe(), 'perModeMessage');

        $this->assertSame(['maxLength' => 'At most ten'], $perMode['constraints']['messages']);
        $this->assertArrayNotHasKey('messages', $perMode['constraintsOnUpdate']);
    }

    #[Test]
    public function a_message_for_a_rule_that_does_not_apply_is_not_sent()
    {
        $this->assertArrayNotHasKey('messages', $this->field($this->describe(), 'unusedMessage')['constraints'] ?? []);
    }

    #[Test]
    public function typed_ui_hints_are_described()
    {
        $hinted = $this->field($this->describe(), 'hinted');

        $this->assertSame([
            'column' => 70,
            'hidden' => true,
            'widget' => 'textarea',
            'placeholder' => 'Type here',
            'help' => 'Some help',
            'group' => 'Main settings',
            'priority' => 5,
            'visibleWhen' => [['rule' => 'if', 'fields' => ['colour'], 'values' => ['r']]],
            'markRequired' => true,
        ], $hinted['ui']);
    }

    #[Test]
    public function visible_when_accepts_the_required_when_shape()
    {
        $field = $this->field($this->describe(), 'visibleByShape');

        $this->assertSame([['rule' => 'with', 'fields' => ['code']], ['rule' => 'without', 'fields' => ['colour']]], $field['ui']['visibleWhen']);
    }

    #[Test]
    public function a_visible_when_shorthand_points_at_the_field_it_names()
    {
        $field = $this->field($this->describe(), 'visibleByShorthand');

        $this->assertSame([['rule' => 'with', 'fields' => ['visibleByShape']]], $field['ui']['visibleWhen']);
    }

    #[Test]
    public function visible_when_reads_the_same_spellings_in_both_forms()
    {
        $field = $this->field($this->describe(), 'visibleBySpelling');

        $this->assertSame([
            ['rule' => 'with', 'fields' => ['code']],
            ['rule' => 'withAll', 'fields' => ['code', 'groups']],
            ['rule' => 'without', 'fields' => ['colour']],
            ['rule' => 'with', 'fields' => ['hinted']],
        ], $field['ui']['visibleWhen']);
    }

    #[Test]
    public function visible_when_reads_a_backed_enum_case_as_its_value()
    {
        $field = $this->field($this->requestDescriptor('scratch-hinted'), 'visibleByCase');

        $this->assertSame([['rule' => 'if', 'fields' => ['colour'], 'values' => ['r']]], $field['ui']['visibleWhen']);
    }

    #[Test]
    public function unreadable_visible_when_conditions_are_dropped_and_logged_in_debug_mode()
    {
        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $descriptor = $this->requestDescriptor('scratch-conditional');

        $this->assertSame([['rule' => 'with', 'fields' => ['code']]], $this->field($descriptor, 'partlyReadable')['ui']['visibleWhen']);
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'unreadable'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'withoutValueList'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'closure'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'object'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'objectWithProperties'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'pureCase'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'caseAsField'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'emptyField'));
        $this->assertArrayNotHasKey('ui', $this->field($descriptor, 'unconditional'));

        $unreadable = ['partlyReadable', 'unreadable', 'withoutValueList', 'closure', 'object', 'objectWithProperties', 'pureCase', 'caseAsField', 'emptyField'];

        foreach ($unreadable as $name) {
            $this->assertTrue($log->hasWarningThatContains("on field [$name] of resource [scratch-conditional]"), $name);
        }

        $this->assertCount(count($unreadable), $log->getRecords());
        $this->assertTrue($log->hasWarningThatPasses(
            fn (LogRecord $record) => str_contains($record->message, '[partlyReadable]')
                && str_contains($record->message, 'sometimes')
                && ! str_contains($record->message, 'with:code')
        ), 'Only the unreadable condition of partlyReadable is logged.');
    }

    #[Test]
    public function unreadable_visible_when_conditions_are_not_logged_outside_debug_mode()
    {
        $this->config('debug', false);

        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $this->assertArrayNotHasKey('ui', $this->field($this->requestDescriptor('scratch-conditional'), 'unreadable'));
        $this->assertSame([], $log->getRecords());
    }

    #[Test]
    public function unknown_ui_keys_are_logged_in_debug_mode()
    {
        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $typo = $this->field($this->describe(), 'typo');

        $this->assertSame(1, $typo['ui']['colum']);
        $this->assertTrue($log->hasWarningThatContains('Unknown ui hint(s) [colum] on field [typo] of resource [scratch-hinted]'));
        $this->assertCount(1, $log->getRecords());
    }

    #[Test]
    public function filters_get_the_same_named_field_label_and_its_enum_labels()
    {
        $colour = $this->filter($this->describe(), 'colour');

        $this->assertSame('Colour', $colour['label']);
        $this->assertSame(['b' => 'Blue (filter)', 'r' => 'Red', 'g' => 'Green'], $colour['enumLabels']);
        $this->assertTrue($colour['multiple']);
        $this->assertSame('r', $colour['default']);
    }

    #[Test]
    public function filters_get_the_conventional_or_the_humanised_label()
    {
        $descriptor = $this->describe();

        $this->assertSame('Conventional filter', $this->filter($descriptor, 'convention')['label']);
        $this->assertSame('Unlabelled thing', $this->filter($descriptor, 'unlabelledThing')['label']);
    }

    #[Test]
    public function the_values_of_a_filter_are_published_as_strings()
    {
        $descriptor = $this->requestDescriptor('scratch-hinted');
        $level = $this->filter($descriptor, 'level');

        $this->assertSame(['1', '2'], $level['enum']);
        $this->assertSame('1', $level['default']);
        $this->assertArrayNotHasKey('enum', $this->filter($descriptor, 'convention'));
    }

    #[Test]
    public function the_backed_enum_cases_of_a_filter_are_published_as_their_values()
    {
        $case = $this->filter($this->requestDescriptor('scratch-hinted'), 'case');

        $this->assertSame(['r', 'untranslated'], $case['enum']);
        $this->assertSame('r', $case['default']);
        $this->assertSame(['r' => 'Red'], $case['enumLabels']);
    }

    #[Test]
    public function the_values_of_a_filter_are_published_as_a_list_whatever_their_keys()
    {
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->describeFilter(GroupSearcher::class, 'convention', [
                    'kind' => 'enum',
                    'enum' => [2 => 'a', 5 => 'b'],
                    'enumLabels' => ['b' => 'Second'],
                ])
        );

        $filter = $this->filter($this->requestDescriptor('scratch-hinted'), 'convention');

        $this->assertSame(['a', 'b'], $filter['enum']);
        $this->assertSame(['b' => 'Second'], $filter['enumLabels']);
        $this->assertArrayNotHasKey('default', $filter);
    }
}

class ScratchHintedResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'scratch-hinted';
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
            Endpoint\Index::make(),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('colour')
                ->in(['r', 'g', 'b'])
                ->writable(),
            Schema\Str::make('code')
                ->required()
                ->regex('/^[a-z]+$/')
                ->rule('max:5')
                ->validationMessages([
                    'code.regex' => 'core.admin.resource.scratch-hinted.message_code',
                    'code.max' => 'Too long',
                    'required' => 'Need a code',
                ])
                ->writable(),
            Schema\Str::make('perModeMessage')
                ->rule('max:10', fn (Context $context) => $context->creating())
                ->rule('min:2')
                ->validationMessages(['perModeMessage.max' => 'At most ten'])
                ->writable(),
            Schema\Str::make('placeholderMessage')
                ->rule('size:4')
                ->rule('in:abcd,wxyz')
                ->rule('required_with:colour')
                ->rule('regex:/^[a-z]+$/')
                ->validationMessages([
                    'placeholderMessage.size' => ':Attribute must be :size long (:min-:max).',
                    'placeholderMessage.in' => 'Pick one of :values for :attribute.',
                    'placeholderMessage.required_with' => 'Needed when :values is set.',
                    'placeholderMessage.regex' => ':attribute must match :format at 10:30.',
                ])
                ->writable(),
            Schema\Str::make('unusedMessage')
                ->validationMessages(['unusedMessage.regex' => 'Never applies'])
                ->writable(),
            Schema\Str::make('hinted')
                ->columnHidden(70)
                ->widget('textarea')
                ->placeholder('Type here')
                ->help('core.admin.resource.scratch-hinted.help_hinted')
                ->group('core.admin.resource.scratch-hinted.group_main')
                ->priority(5)
                ->visibleWhen('if:colour,r')
                ->markRequired(),
            Schema\Str::make('visibleByShape')
                ->visibleWhen([['rule' => 'with', 'fields' => ['code']], 'required_without:colour']),
            Schema\Str::make('visibleByShorthand')
                ->visibleWhen('with:visibleByShape'),
            Schema\Str::make('visibleByCase')
                ->visibleWhen(['rule' => 'if', 'fields' => ['colour'], 'values' => [HintedColour::Red]]),
            Schema\Str::make('visibleBySpelling')
                ->visibleWhen([
                    ['rule' => 'required_with', 'fields' => ['code']],
                    ['rule' => 'with_all', 'fields' => ['attributes.code', 'relationships.groups']],
                    ['rule' => 'requiredWithout', 'fields' => ['colour']],
                    'RequiredWith:hinted',
                ]),
            Schema\Str::make('typo')
                ->ui(['colum' => 1]),
            Schema\Str::make('typedReadOnly')
                ->type(Type\Str::make()->enum(['r', 'untranslated'])),
            Schema\Str::make('typedWritable')
                ->type(Type\Str::make()->enum(['r', 'untranslated']))
                ->writable(),
            Schema\Arr::make('typedItems')
                ->type(Type\Arr::make()->items(Type\Str::make()->enum(['r', 'untranslated']))),
            Schema\Str::make('typedCases')
                ->type(Type\Str::make()->enum(HintedColour::cases())),
            Schema\Str::make('typedPureCases')
                ->type(Type\Str::make()->enum(HintedSuit::cases())),
            Schema\Str::make('typedUnseen')
                ->type(Type\Str::make()->enum(['r']))
                ->hidden()
                ->writable(),
            Schema\Str::make('deserialized')
                ->in(['r'])
                ->deserialize(fn (string $value) => strtolower($value))
                ->writable(),
            Schema\Boolean::make('canEdit')
                ->get(fn () => true),
            Schema\Boolean::make('canDelete')
                ->get(fn () => true),
        ];
    }
}

class ScratchConditionalResource extends ScratchHintedResource
{
    public function type(): string
    {
        return 'scratch-conditional';
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('code'),
            Schema\Str::make('partlyReadable')
                ->visibleWhen([['rule' => 'sometimes', 'fields' => ['code']], 'with:code']),
            Schema\Str::make('unreadable')
                ->visibleWhen('sometimes:code'),
            Schema\Str::make('withoutValueList')
                ->visibleWhen(['rule' => 'if', 'fields' => ['code'], 'values' => 'a']),
            Schema\Str::make('closure')
                ->ui(['visibleWhen' => fn () => true]),
            Schema\Str::make('object')
                ->ui(['visibleWhen' => (object) []]),
            Schema\Str::make('objectWithProperties')
                ->ui(['visibleWhen' => (object) ['rule' => 'with', 'fields' => ['code']]]),
            Schema\Str::make('pureCase')
                ->visibleWhen(['rule' => 'if', 'fields' => ['code'], 'values' => [HintedSuit::Hearts]]),
            Schema\Str::make('caseAsField')
                ->visibleWhen(['rule' => 'with', 'fields' => [HintedColour::Red]]),
            Schema\Str::make('emptyField')
                ->visibleWhen('with:,'),
            Schema\Str::make('unconditional')
                ->visibleWhen('with:code')
                ->ui(['visibleWhen' => null]),
        ];
    }
}

enum HintedColour: string
{
    case Red = 'r';
    case Other = 'untranslated';
}

enum HintedSuit
{
    case Hearts;
}

class ScratchModeratedResource extends ScratchHintedResource
{
    public function type(): string
    {
        return 'scratch-moderated';
    }

    public function fields(): array
    {
        return [
            Schema\Boolean::make('canEdit')
                ->get(fn () => true),
            Schema\Boolean::make('canDelete')
                ->get(fn () => true),
            Schema\Boolean::make('canModerate')
                ->get(fn () => true),
        ];
    }
}

abstract class ScratchNoopFilter implements FilterInterface, DescribesFilter
{
    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
    }
}

class ScratchColourFilter extends ScratchNoopFilter
{
    public function getFilterKey(): string
    {
        return 'colour';
    }

    public function describe(User $actor): ?array
    {
        return ['kind' => 'enum', 'enum' => ['r', 'g', 'b'], 'multiple' => true, 'default' => 'r'];
    }
}

class ScratchConventionFilter extends ScratchNoopFilter
{
    public function getFilterKey(): string
    {
        return 'convention';
    }

    public function describe(User $actor): ?array
    {
        return ['kind' => 'string'];
    }
}

class ScratchLevelFilter extends ScratchNoopFilter
{
    public function getFilterKey(): string
    {
        return 'level';
    }

    public function describe(User $actor): ?array
    {
        return ['kind' => 'enum', 'enum' => [1, 2], 'default' => 1];
    }
}

class ScratchCaseFilter extends ScratchNoopFilter
{
    public function getFilterKey(): string
    {
        return 'case';
    }

    public function describe(User $actor): ?array
    {
        return ['kind' => 'enum', 'enum' => HintedColour::cases(), 'default' => HintedColour::Red, 'enumLabels' => ['r' => 'Red']];
    }
}

class ScratchUnlabelledThingFilter extends ScratchNoopFilter
{
    public function getFilterKey(): string
    {
        return 'unlabelledThing';
    }

    public function describe(User $actor): ?array
    {
        return ['kind' => 'string'];
    }
}
