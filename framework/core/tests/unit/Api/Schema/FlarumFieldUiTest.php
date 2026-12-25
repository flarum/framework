<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api\Schema;

use Flarum\Api\Describe\FieldDescriber;
use Flarum\Api\Schema\Str;
use Flarum\Testing\unit\TestCase;
use Illuminate\Support\Stringable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class FlarumFieldUiTest extends TestCase
{
    #[Test]
    public function typed_methods_write_ui_hints()
    {
        $field = Str::make('title')
            ->column(80)
            ->widget('textarea')
            ->placeholder('core.some.placeholder')
            ->help('Help text')
            ->group('core.some.group')
            ->priority(10)
            ->display('name')
            ->visibleWhen('if:type,developer')
            ->markRequired();

        $this->assertSame([
            'column' => 80,
            'widget' => 'textarea',
            'placeholder' => 'core.some.placeholder',
            'help' => 'Help text',
            'group' => 'core.some.group',
            'priority' => 10,
            'display' => 'name',
            'visibleWhen' => 'if:type,developer',
            'markRequired' => true,
        ], $field->getUi());
    }

    #[Test]
    public function column_hidden_offers_a_hidden_column()
    {
        $this->assertSame(['column' => true, 'hidden' => true], Str::make('a')->columnHidden()->getUi());
        $this->assertSame(['column' => 20, 'hidden' => true], Str::make('a')->columnHidden(20)->getUi());
    }

    #[Test]
    public function typed_methods_and_free_form_hints_merge()
    {
        $field = Str::make('a')->ui(['column' => true, 'custom' => 1])->column(false)->ui(['label' => 'A']);

        $this->assertSame(['column' => false, 'custom' => 1, 'label' => 'A'], $field->getUi());
    }

    #[Test]
    public function visible_when_conditions_are_normalised()
    {
        $this->assertSame([['rule' => 'if', 'fields' => ['type'], 'values' => ['developer', 'session']]], FieldDescriber::conditions('if:type,developer,session'));
        $this->assertSame([['rule' => 'without', 'fields' => ['token']]], FieldDescriber::conditions('required_without:token'));
        $this->assertSame([['rule' => 'withAll', 'fields' => ['a', 'b']]], FieldDescriber::conditions(['with_all:a,b']));
        $this->assertSame([['rule' => 'with', 'fields' => ['a']]], FieldDescriber::conditions(['rule' => 'with', 'fields' => ['a']]));
        $this->assertSame([['rule' => 'if', 'fields' => ['a'], 'values' => ['1', null]]], FieldDescriber::conditions([['rule' => 'if', 'fields' => ['a'], 'values' => [1, null]]]));
        $this->assertSame([['rule' => 'if', 'fields' => ['a'], 'values' => ['true', 'false']]], FieldDescriber::conditions(['rule' => 'if', 'fields' => ['a'], 'values' => [true, false]]));
        $this->assertSame([], FieldDescriber::conditions([['nonsense' => true], 42]));
        $this->assertSame([], FieldDescriber::conditions(null));
    }

    #[Test]
    #[DataProvider('spellings')]
    public function every_spelling_of_a_condition_keeps_field_names_and_values(string $condition, array $expected)
    {
        $this->assertSame([$expected], FieldDescriber::conditions($condition));
        $this->assertSame([$expected], FieldDescriber::conditions($expected));
    }

    public static function spellings(): array
    {
        $with = ['rule' => 'with', 'fields' => ['displayName']];
        $withAll = ['rule' => 'withAll', 'fields' => ['firstName', 'lastName']];
        $if = ['rule' => 'if', 'fields' => ['postKind'], 'values' => ['inProgress', 'On hold', 'DONE']];

        return [
            'with' => ['with:displayName', $with],
            'required_with' => ['required_with:displayName', $with],
            'with_all' => ['with_all:firstName,lastName', $withAll],
            'withAll' => ['withAll:firstName,lastName', $withAll],
            'required_with_all' => ['required_with_all:firstName,lastName', $withAll],
            'if' => ['if:postKind,inProgress,On hold,DONE', $if],
            'required_if' => ['required_if:postKind,inProgress,On hold,DONE', $if],
            'requiredWith' => ['requiredWith:displayName', $with],
            'required-if' => ['required-if:postKind,inProgress,On hold,DONE', $if],
            'RequiredIf' => ['RequiredIf:postKind,inProgress,On hold,DONE', $if],
        ];
    }

    #[Test]
    #[DataProvider('ruleNames')]
    public function both_forms_of_a_condition_read_the_same_rule_names(string $rule, string $expected)
    {
        $this->assertSame([['rule' => $expected, 'fields' => ['postKind'], 'values' => ['a']]], FieldDescriber::conditions(['rule' => $rule, 'fields' => ['postKind'], 'values' => ['a']]));
        $this->assertSame($expected, FieldDescriber::conditions("$rule:postKind,a")[0]['rule'] ?? null);
    }

    public static function ruleNames(): array
    {
        return [
            'with' => ['with', 'with'],
            'required_with' => ['required_with', 'with'],
            'withAll' => ['withAll', 'withAll'],
            'with_all' => ['with_all', 'withAll'],
            'required_with_all' => ['required_with_all', 'withAll'],
            'without' => ['without', 'without'],
            'required_without' => ['required_without', 'without'],
            'withoutAll' => ['withoutAll', 'withoutAll'],
            'without_all' => ['without_all', 'withoutAll'],
            'required_without_all' => ['required_without_all', 'withoutAll'],
            'if' => ['if', 'if'],
            'required_if' => ['required_if', 'if'],
            'unless' => ['unless', 'unless'],
            'required_unless' => ['required_unless', 'unless'],
            'ifAccepted' => ['ifAccepted', 'ifAccepted'],
            'if_accepted' => ['if_accepted', 'ifAccepted'],
            'required_if_accepted' => ['required_if_accepted', 'ifAccepted'],
            'ifDeclined' => ['ifDeclined', 'ifDeclined'],
            'if_declined' => ['if_declined', 'ifDeclined'],
            'required_if_declined' => ['required_if_declined', 'ifDeclined'],
            'requiredWith' => ['requiredWith', 'with'],
            'required-with' => ['required-with', 'with'],
            'RequiredWithAll' => ['RequiredWithAll', 'withAll'],
            'requiredIfAccepted' => ['requiredIfAccepted', 'ifAccepted'],
            'With' => ['With', 'with'],
            'with-all' => ['with-all', 'withAll'],
        ];
    }

    #[Test]
    public function both_forms_of_a_condition_strip_the_prefix_of_a_field()
    {
        $expected = [['rule' => 'with', 'fields' => ['displayName', 'groups']]];

        $this->assertSame($expected, FieldDescriber::conditions('with:attributes.displayName,relationships.groups'));
        $this->assertSame($expected, FieldDescriber::conditions(['rule' => 'with', 'fields' => ['attributes.displayName', 'relationships.groups']]));
    }

    #[Test]
    public function a_backed_enum_case_is_read_as_its_value()
    {
        $this->assertSame(
            [['rule' => 'if', 'fields' => ['kind'], 'values' => ['event', '2', 'b']]],
            FieldDescriber::conditions(['rule' => 'if', 'fields' => ['kind'], 'values' => [ConditionKind::Event, ConditionLevel::High, 'b']])
        );
    }

    #[Test]
    public function a_stringable_value_is_read_as_its_string()
    {
        $this->assertSame(
            [['rule' => 'if', 'fields' => ['kind'], 'values' => ['event', 'b']]],
            FieldDescriber::conditions(['rule' => 'if', 'fields' => ['kind'], 'values' => [new Stringable('event'), 'b']])
        );
    }

    #[Test]
    #[DataProvider('unreadableConditions')]
    public function a_condition_that_cannot_be_read_is_dropped(string|array $condition)
    {
        $this->assertSame([], FieldDescriber::conditions([$condition]));
        $this->assertSame([['rule' => 'with', 'fields' => ['a']]], FieldDescriber::conditions([$condition, 'with:a']));
    }

    public static function unreadableConditions(): array
    {
        return [
            'an unknown rule' => [['rule' => 'sometimes', 'fields' => ['x']]],
            'an unknown rule as a string' => ['sometimes:x'],
            'a required rule that is no condition' => [['rule' => 'requiredArrayKeys', 'fields' => ['x']]],
            'a required rule that is no condition as a string' => ['requiredArrayKeys:x'],
            'a rule name with parameters' => [['rule' => 'with:x', 'fields' => ['y']]],
            'no field' => [['rule' => 'with', 'fields' => []]],
            'no field as a string' => ['with'],
            'only empty fields' => [['rule' => 'with', 'fields' => ['']]],
            'only empty fields as a string' => ['with:,'],
            'an empty field beside a named one' => [['rule' => 'with', 'fields' => ['x', '']]],
            'an empty field beside a named one as a string' => ['with:x,'],
            'an empty field after the prefix' => [['rule' => 'with', 'fields' => ['attributes.']]],
            'an empty field after the prefix as a string' => ['with:attributes.'],
            'an empty field with values' => [['rule' => 'if', 'fields' => [''], 'values' => ['y']]],
            'an empty field with values as a string' => ['if:,y'],
            'no field to be accepted' => [['rule' => 'if_accepted', 'fields' => []]],
            'no field to be accepted as a string' => ['if_accepted'],
            'if without values' => [['rule' => 'if', 'fields' => ['x']]],
            'if without values as a string' => ['if:x'],
            'if with an empty list of values' => [['rule' => 'if', 'fields' => ['x'], 'values' => []]],
            'if with a value that is not in a list' => [['rule' => 'if', 'fields' => ['x'], 'values' => 'y']],
            'unless without values' => [['rule' => 'unless', 'fields' => ['x']]],
            'unless without values as a string' => ['unless:x'],
            'a value that is a pure enum case' => [['rule' => 'if', 'fields' => ['x'], 'values' => ['y', ConditionSuit::Hearts]]],
            'a value that is an object' => [['rule' => 'if', 'fields' => ['x'], 'values' => ['y', (object) []]]],
            'a value that is an array' => [['rule' => 'if', 'fields' => ['x'], 'values' => ['y', ['z']]]],
            'a field that is a backed enum case' => [['rule' => 'with', 'fields' => ['x', ConditionKind::Event]]],
            'a field that is a pure enum case' => [['rule' => 'with', 'fields' => ['x', ConditionSuit::Hearts]]],
            'a field that is an object' => [['rule' => 'with', 'fields' => ['x', (object) []]]],
            'a field that is an array' => [['rule' => 'with', 'fields' => ['x', ['y']]]],
            'a field that is a number' => [['rule' => 'with', 'fields' => ['x', 1]]],
            'a field that is null' => [['rule' => 'with', 'fields' => ['x', null]]],
        ];
    }
}

enum ConditionKind: string
{
    case Event = 'event';
}

enum ConditionLevel: int
{
    case High = 2;
}

enum ConditionSuit
{
    case Hearts;
}
