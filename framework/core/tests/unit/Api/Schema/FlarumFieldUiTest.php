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
            ->columnHidden(80)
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
            'hidden' => true,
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
    public function hints_merge_and_survive_a_later_schema()
    {
        $field = Str::make('a')->ui(['column' => true, 'custom' => 1])->column(false)->ui(['label' => 'A'])->schema(['foo' => 1]);

        $this->assertSame(['column' => false, 'custom' => 1, 'label' => 'A'], $field->getUi());
    }

    public static function conditions(): array
    {
        $if = ['rule' => 'if', 'fields' => ['postKind'], 'values' => ['inProgress', 'On hold']];
        $withAll = ['rule' => 'withAll', 'fields' => ['displayName', 'groups']];

        return [
            'string' => ['if:postKind,inProgress,On hold', $if],
            'string with the prefix' => ['required_if:postKind,inProgress,On hold', $if],
            'string in studly case' => ['RequiredIf:postKind,inProgress,On hold', $if],
            'string in camel case' => ['withAll:attributes.displayName,relationships.groups', $withAll],
            'array' => [$if, $if],
            'array with the prefix' => [['rule' => 'required_if'] + $if, $if],
            'array in snake case' => [['rule' => 'with_all', 'fields' => ['attributes.displayName', 'relationships.groups']], $withAll],
            'values that are no strings' => [
                ['rule' => 'if', 'fields' => ['a'], 'values' => [1, null, true, false, ConditionLevel::High, new Stringable('b')]],
                ['rule' => 'if', 'fields' => ['a'], 'values' => ['1', null, 'true', 'false', '2', 'b']],
            ],
        ];
    }

    #[Test]
    #[DataProvider('conditions')]
    public function a_visible_when_condition_is_read_in_every_form(string|array $given, array $expected)
    {
        $this->assertSame([$expected], FieldDescriber::conditions($given));
    }

    public static function unreadableConditions(): array
    {
        return [
            'an unknown rule' => ['sometimes:x'],
            'an unknown rule in array form' => [['rule' => 'sometimes', 'fields' => ['x']]],
            'no rule' => [['fields' => ['x']]],
            'a rule name with parameters' => [['rule' => 'with:x', 'fields' => ['y']]],
            'no field' => ['with'],
            'no field in array form' => [['rule' => 'with', 'fields' => []]],
            'an empty field' => ['with:x,'],
            'a field that is no string' => [['rule' => 'with', 'fields' => ['x', ConditionLevel::High]]],
            'no values' => [['rule' => 'if', 'fields' => ['x']]],
            'values that are no list' => [['rule' => 'if', 'fields' => ['x'], 'values' => 'y']],
            'a value that is a pure enum case' => [['rule' => 'if', 'fields' => ['x'], 'values' => ['y', ConditionSuit::Hearts]]],
        ];
    }

    #[Test]
    #[DataProvider('unreadableConditions')]
    public function a_condition_that_cannot_be_read_is_dropped(string|array $condition)
    {
        $this->assertSame([['rule' => 'with', 'fields' => ['a']]], FieldDescriber::conditions([$condition, 'with:a']));
    }
}

enum ConditionLevel: int
{
    case High = 2;
}

enum ConditionSuit
{
    case Hearts;
}
