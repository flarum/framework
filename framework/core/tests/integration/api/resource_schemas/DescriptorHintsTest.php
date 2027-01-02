<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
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
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tobyz\JsonApiServer\Schema\Field\Field;
use Tobyz\JsonApiServer\Schema\Type;

class DescriptorHintsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            new Extend\Locales(__DIR__.'/fixtures/locale'),
            (new Extend\ApiResource(ScratchHintedResource::class))->describable(),
        );
    }

    private function describe(): array
    {
        $response = $this->send($this->request('GET', '/api/resource-schemas/scratch-hinted', ['authenticatedAs' => 1]));
        $body = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode(), $body);

        return json_decode($body, true)['data']['attributes'];
    }

    private function addFields(Field ...$fields): void
    {
        $this->extend((new Extend\ApiResource(ScratchHintedResource::class))->fields(fn () => $fields));
    }

    private function fields(): array
    {
        return array_column($this->describe()['fields'], null, 'name');
    }

    #[Test]
    public function the_type_label_is_translated_or_else_made_from_the_type()
    {
        $this->assertSame(['one' => 'Scratch hinted', 'other' => 'Hinted things'], $this->describe()['label']);
    }

    #[Test]
    public function the_extender_overrides_and_removes_row_abilities()
    {
        $this->extend((new Extend\ApiResource(ScratchHintedResource::class))->rowAbilities(['edit' => 'canModerate', 'delete' => null]));

        $this->assertSame(['edit' => 'canModerate'], $this->describe()['rowAbilities']);
    }

    #[Test]
    public function a_field_label_is_the_hint_the_conventional_translation_or_the_name()
    {
        $this->addFields(
            Schema\Str::make('byKey')->ui(['label' => 'core.admin.resource.scratch-hinted.label_other']),
            Schema\Str::make('literal')->ui(['label' => 'Custom label']),
            Schema\Str::make('byConvention'),
            Schema\Str::make('fromName'),
        );

        $labels = array_column($this->fields(), 'label', 'name');

        $this->assertSame('Hinted things', $labels['byKey']);
        $this->assertSame('Custom label', $labels['literal']);
        $this->assertSame('Conventional label', $labels['byConvention']);
        $this->assertSame('From name', $labels['fromName']);
    }

    #[Test]
    public function enum_values_with_a_translation_get_a_label()
    {
        $typed = Type\Str::make()->enum([HintedColour::Red, HintedSuit::Hearts, 'untranslated']);

        $this->addFields(
            Schema\Str::make('colour')->in(['r', 'g', 'b'])->writable(),
            Schema\Str::make('typed')->type($typed)->writable(),
            Schema\Arr::make('typedItems')->type(Type\Arr::make()->items($typed)),
            Schema\Str::make('unseen')->type($typed)->hidden()->writable(),
            Schema\Str::make('deserialized')->in(['r'])->deserialize(fn (string $value) => strtolower($value))->writable(),
        );

        $fields = $this->fields();

        $this->assertSame(['r' => 'Red', 'g' => 'Green'], $fields['colour']['enumLabels']);
        $this->assertSame(['r' => 'Red'], $fields['typed']['enumLabels']);
        $this->assertSame(['r' => 'Red'], $fields['typedItems']['enumLabels']);
        $this->assertArrayNotHasKey('enumLabels', $fields['unseen']);
        $this->assertArrayNotHasKey('enumLabels', $fields['deserialized']);
    }

    #[Test]
    public function custom_messages_are_keyed_by_the_constraint_they_explain()
    {
        $this->addFields(
            Schema\Str::make('code')
                ->required()
                ->regex('/^[a-z]+$/')
                ->rule('max:5', fn (Context $context) => $context->creating())
                ->validationMessages([
                    'code.regex' => 'core.admin.resource.scratch-hinted.message_code',
                    'code.max' => 'Too long',
                    'required' => 'Need a code',
                ])
                ->writable(),
            Schema\Str::make('filledIn')
                ->required()
                ->default('x')
                ->validationMessages(['filledIn.required' => 'Must not be empty'])
                ->writable(),
            Schema\Str::make('ownFilled')
                ->required()
                ->rule('filled')
                ->default('x')
                ->validationMessages(['ownFilled.required' => 'Must not be empty', 'ownFilled.filled' => 'Own filled message'])
                ->writable(),
        );

        $fields = $this->fields();
        $onUpdate = ['pattern' => 'The code must be lowercase letters.', 'required' => 'Need a code'];

        $this->assertEquals($onUpdate + ['maxLength' => 'Too long'], $fields['code']['constraints']['messages']);
        $this->assertSame($onUpdate, $fields['code']['constraintsOnUpdate']['messages']);
        $this->assertSame(['filled' => 'Must not be empty'], $fields['filledIn']['constraints']['messages']);
        $this->assertSame(['required' => 'Must not be empty'], $fields['filledIn']['constraintsOnUpdate']['messages']);
        $this->assertSame('Own filled message', $fields['ownFilled']['constraints']['messages']['filled']);
    }

    #[Test]
    public function message_placeholders_are_filled_or_the_message_is_dropped()
    {
        $this->addFields(
            Schema\Str::make('someText')
                ->rule('size:4')
                ->rule('in:abcd,wxyz')
                ->rule('required_with:byConvention')
                ->rule('regex:/^[a-z]+$/')
                ->validationMessages([
                    'someText.size' => ':Attribute must be :size long (:min-:max).',
                    'someText.in' => 'Pick one of :values for :attribute.',
                    'someText.required_with' => 'Needed when :values is set.',
                    'someText.regex' => ':attribute must match :format at 10:30.',
                ])
                ->writable()
        );

        $this->assertSame([
            'minLength' => 'Some text must be 4 long (4-4).',
            'maxLength' => 'Some text must be 4 long (4-4).',
            'enum' => 'Pick one of abcd, wxyz for some text.',
            'required' => 'Needed when by convention is set.',
        ], $this->fields()['someText']['constraints']['messages']);
    }

    #[Test]
    public function the_texts_of_ui_hints_are_translated()
    {
        $this->addFields(
            Schema\Str::make('hinted')
                ->placeholder('Type here')
                ->help('core.admin.resource.scratch-hinted.label_other')
                ->group('core.admin.resource.scratch-hinted.label_other')
                ->priority(5)
                ->visibleWhen('if:colour,r')
        );

        $this->assertSame([
            'placeholder' => 'Type here',
            'help' => 'Hinted things',
            'group' => 'Hinted things',
            'priority' => 5,
            'visibleWhen' => [['rule' => 'if', 'fields' => ['colour'], 'values' => ['r']]],
        ], $this->fields()['hinted']['ui']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function mistakes_in_ui_hints_are_logged_in_debug_mode(bool $debug)
    {
        $this->config('debug', $debug);
        $this->addFields(
            Schema\Str::make('typo')->ui(['colum' => 1]),
            Schema\Str::make('partlyReadable')->visibleWhen(['sometimes:code', 'with:code']),
            Schema\Str::make('unreadable')->ui(['visibleWhen' => fn () => true]),
            Schema\Str::make('unconditional')->visibleWhen('with:code')->ui(['visibleWhen' => null]),
        );

        $log = new TestHandler();
        $this->app()->getContainer()->instance('log', new Logger('test', [$log]));

        $fields = $this->fields();

        $this->assertSame(['colum' => 1], $fields['typo']['ui']);
        $this->assertSame([['rule' => 'with', 'fields' => ['code']]], $fields['partlyReadable']['ui']['visibleWhen']);
        $this->assertArrayNotHasKey('ui', $fields['unreadable']);

        $this->assertCount($debug ? 3 : 0, $log->getRecords());

        foreach ($debug ? ['typo', 'partlyReadable', 'unreadable'] : [] as $name) {
            $this->assertTrue($log->hasWarningThatContains("on field [$name] of resource [scratch-hinted]"), $name);
        }
    }

    #[Test]
    public function filters_get_labels_and_values_as_strings()
    {
        $this->addFields(Schema\Str::make('colour')->in(['r', 'g', 'b'])->writable());
        $this->extend(
            (new Extend\SearchDriver(DatabaseSearchDriver::class))
                ->addFilter(GroupSearcher::class, ScratchColourFilter::class)
                ->addFilter(GroupSearcher::class, ScratchConventionFilter::class)
                ->addFilter(GroupSearcher::class, ScratchUnlabelledThingFilter::class)
        );

        $filters = array_column($this->describe()['filters'], null, 'key');

        // The label and those of `r` and `g` are the field's.
        $this->assertSame('Colour', $filters['colour']['label']);
        $this->assertSame(['b' => 'Blue (filter)', 'r' => 'Red', 'g' => 'Green'], $filters['colour']['enumLabels']);

        $this->assertSame('Conventional filter', $filters['convention']['label']);

        $this->assertSame([
            'key' => 'unlabelledThing',
            'kind' => 'enum',
            'enum' => ['1', 'r'],
            'default' => 'r',
            'enumLabels' => ['r' => 'Literal'],
            'label' => 'Unlabelled thing',
        ], $filters['unlabelledThing']);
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
            Schema\Boolean::make('canEdit'),
            Schema\Boolean::make('canDelete'),
            Schema\Boolean::make('canModerate'),
        ];
    }
}

enum HintedColour: string
{
    case Red = 'r';
}

enum HintedSuit
{
    case Hearts;
}

abstract class ScratchFilter implements FilterInterface, DescribesFilter
{
    protected string $key;
    protected array $description;

    public function getFilterKey(): string
    {
        return $this->key;
    }

    public function describe(User $actor): ?array
    {
        return $this->description;
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
    }
}

class ScratchColourFilter extends ScratchFilter
{
    protected string $key = 'colour';
    protected array $description = ['kind' => 'enum', 'enum' => ['r', 'g', 'b']];
}

class ScratchConventionFilter extends ScratchFilter
{
    protected string $key = 'convention';
    protected array $description = ['kind' => 'string'];
}

class ScratchUnlabelledThingFilter extends ScratchFilter
{
    protected string $key = 'unlabelledThing';
    protected array $description = [
        'kind' => 'enum',
        'enum' => [2 => 1, 5 => HintedColour::Red],
        'default' => HintedColour::Red,
        'enumLabels' => ['r' => 'Literal'],
    ];
}
