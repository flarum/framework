<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api\Schema;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Create;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\Endpoint\Update;
use Flarum\Api\JsonApi;
use Flarum\Api\Schema\Attribute;
use Flarum\Testing\unit\TestCase;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

class HasValidationRulesTest extends TestCase
{
    public static function matchingRules(): array
    {
        return [
            'name' => ['max:3', 'max'],
            'leading parameters' => ['unique:users,email', 'unique:users'],
            'rule returned from a closure' => [fn () => 'max:3', 'max'],
            'array rule' => [['max', 3], 'max:3'],
            'name of a rule object' => [Rule::in(['a', 'b']), 'in:a'],
            'class of a fluent rule' => [Rule::numeric()->max(3), Numeric::class],
        ];
    }

    #[Test]
    #[DataProvider('matchingRules')]
    public function removes_a_matching_rule(mixed $rule, string $search): void
    {
        $field = Attribute::make('value')->rules([$rule], true)->removeRule($search);

        $this->assertSame([], $this->evaluatedRules($field));
    }

    public static function differentRules(): array
    {
        return [
            'name with the same prefix' => ['min_digits:5', 'min'],
            'parameter at another position' => ['between:1,5', 'between:5'],
            'parameter after an enum case' => [['in', Status::Open, 'a'], 'in:a'],
            'name an enum rule is cast to' => [Rule::enum(Status::class), 'in'],
            'constraint of a conditional rule' => [Rule::when(true, 'max:3'), 'max'],
            'name of a fluent array rule' => [Rule::array(['a']), 'array'],
            'name of a fluent date rule' => [Rule::date()->format('Y-m-d')->after('2020-01-01'), 'date_format'],
            'name of a fluent numeric rule' => [Rule::numeric(), 'numeric'],
            'name of a fluent string rule' => [Rule::string(), 'string'],
        ];
    }

    #[Test]
    #[DataProvider('differentRules')]
    public function keeps_a_rule_that_does_not_match(mixed $rule, string $search): void
    {
        $field = Attribute::make('value')->rules([$rule], true)->replaceRule($search, 'required');

        $this->assertSame([$rule], $this->evaluatedRules($field));
    }

    #[Test]
    public function does_not_list_a_rule_that_is_removed_or_replaced_everywhere(): void
    {
        $field = Attribute::make('value')->rule('max:80')->replaceRule('max', 'max:200');

        $this->assertSame(['max:200'], array_column($field->getRules(), 'rule'));
        $this->assertSame([], $field->removeRule('max')->getRules());
    }

    #[Test]
    public function keeps_a_rule_added_after_the_removal(): void
    {
        $field = Attribute::make('value')->rule(fn () => 'max:3')->removeRule('max')->rule(fn () => 'max:5');

        $this->assertSame(['max:5'], $this->evaluatedRules($field));
    }

    #[Test]
    public function removes_or_replaces_a_rule_only_where_the_condition_holds(): void
    {
        $updating = fn (Context $context, stdClass $model) => $context->updating();
        $field = Attribute::make('value')
            ->rules('min:1|max:3', true)
            ->removeRule('min', $updating)
            ->replaceRule('max', 'max:5', $updating);

        $this->assertSame(['min:1', 'max:3'], $this->evaluatedRules($field, Create::make()));
        $this->assertSame(['max:5'], $this->evaluatedRules($field, Update::make()));
    }

    #[Test]
    public function a_replacement_keeps_the_position_and_condition_of_the_replaced_rule(): void
    {
        foreach (['integer', fn () => 'integer'] as $rule) {
            $field = Attribute::make('value')
                ->rule($rule, fn (Context $context) => $context->creating())
                ->rule('max:3')
                ->replaceRule('integer', fn (Context $context, stdClass $model) => 'date');

            $this->assertSame(['date', 'max:3'], $this->evaluatedRules($field, Create::make()));
            $this->assertSame(['max:3'], $this->evaluatedRules($field, Update::make()));
        }
    }

    #[Test]
    public function a_later_removal_matches_what_a_conditional_replacement_left(): void
    {
        $field = Attribute::make('value')
            ->rule('max:3')
            ->replaceRule('max', 'min:3', fn (Context $context) => $context->creating())
            ->removeRule('max');

        $this->assertSame(['min:3'], $this->evaluatedRules($field, Create::make()));
        $this->assertSame([], $this->evaluatedRules($field, Update::make()));
    }

    #[Test]
    public function many_conditional_replacements_of_a_rule_keep_it_a_single_entry(): void
    {
        $active = [];
        $field = Attribute::make('value')->rule('max:0');

        foreach (range(1, 10) as $max) {
            $field->replaceRule('max', "max:$max", function () use ($max, &$active) {
                return in_array($max, $active);
            });
        }

        $this->assertCount(1, $field->getRules());
        $this->assertSame(['max:0'], $this->evaluatedRules($field));

        $active = [3, 7];

        $this->assertSame(['max:7'], $this->evaluatedRules($field));
    }

    #[Test]
    public function evaluates_rules_and_conditions_once_per_validation(): void
    {
        $calls = [];
        $counting = function (string $name, mixed $result) use (&$calls) {
            return function () use ($name, $result, &$calls) {
                $calls[] = $name;

                return $result;
            };
        };

        $field = Attribute::make('value')
            ->rule($counting('rule', 'max:3'), $counting('rule condition', true))
            ->rule($counting('inactive rule', 'max:4'), false)
            ->rule(fn () => 'max:5')
            ->replaceRule('max', 'max:6', $counting('replacement condition', true))
            ->removeRule('min', $counting('condition without a match', true));

        $this->assertSame(['max:6', 'max:6'], $this->evaluatedRules($field));
        $this->assertEquals(['rule' => 1, 'rule condition' => 1, 'replacement condition' => 1], array_count_values($calls));
    }

    public static function rulesWithCallback(): array
    {
        return [
            [RequiredIf::class, 'required'],
            [RequiredUnless::class, ''],
            [ExcludeIf::class, 'exclude'],
            [ExcludeUnless::class, ''],
            [ProhibitedIf::class, 'prohibited'],
            [ProhibitedUnless::class, ''],
        ];
    }

    #[Test]
    #[DataProvider('rulesWithCallback')]
    public function runs_the_callback_of_a_rule_object_once_per_entry(string $class, string $expected): void
    {
        $calls = 0;
        $rule = new $class(function () use (&$calls) {
            $calls++;

            return true;
        });

        $field = Attribute::make('value')
            ->rules([$rule, fn () => 'max:3'], true)
            ->replaceRule('max', fn () => $rule)
            ->removeRule('min');

        $this->assertSame([$expected, $expected], array_map(strval(...), $this->evaluatedRules($field)));
        $this->assertSame(2, $calls);
    }

    private function evaluatedRules(Attribute $field, ?Endpoint $endpoint = null): array
    {
        $context = (new Context(new JsonApi(), new ServerRequest()))
            ->withEndpoint($endpoint ?? Create::make())
            ->withModel(new stdClass);

        return $field->getValidationRules($context)[$field->name];
    }
}

enum Status: string
{
    case Open = 'open';
}
