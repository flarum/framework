<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api\Schema;

use Closure;
use DateTime;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Create;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\Endpoint\Show;
use Flarum\Api\Endpoint\Update;
use Flarum\Api\JsonApi;
use Flarum\Api\Schema\Attribute;
use Flarum\Api\Schema\Str;
use Flarum\Testing\unit\TestCase;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Factory;
use Illuminate\Validation\PresenceVerifierInterface;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use Illuminate\Validation\Rules\Unique;
use Laminas\Diactoros\ServerRequest;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

class HasValidationRulesTest extends TestCase
{
    public static function matchingRules(): array
    {
        return [
            'name' => ['max:3', 'max'],
            'name that is also a PHP function' => ['date', 'date'],
            'all parameters' => ['unique:users,email', 'unique:users,email'],
            'first parameter' => ['unique:users,email', 'unique:users'],
            'first of several fields' => ['required_without:token,nickname', 'required_without:token', null],
            'short type name' => ['integer', 'int'],
            'regex containing commas' => ['regex:/^[a-z]{1,3}$/', 'regex:/^[a-z]{1,3}$/'],
            'first parameter of a rule object' => [fn (): In => Rule::in(['a', 'b']), 'in:a'],
            'class of a rule object' => [fn () => new RejectingRule, RejectingRule::class],
            'name of an array rule' => [fn () => ['max', 3], 'max:3'],
            'class of a fluent rule' => [fn () => Rule::numeric()->max(3), Numeric::class],
            'class of a conditional rule' => [fn () => Rule::when(true, 'max:3'), ConditionalRules::class],
        ];
    }

    #[Test]
    #[DataProvider('matchingRules')]
    public function removes_a_matching_rule(string|Closure $rule, string $remove, ?string $value = 'abcd'): void
    {
        $field = Attribute::make('value')->rule($rule);

        $this->assertRejected($field, $value, takenColumn: 'email');
        $this->assertAccepted($field->removeRule($remove), $value, takenColumn: 'email');
    }

    #[Test]
    public function removing_the_type_rule_removes_the_only_type_check(): void
    {
        $field = Str::make('value');

        $this->assertRejected($field, 123);
        $this->assertAccepted($field->removeRule('string'), 123);
    }

    #[Test]
    public function removing_required_makes_a_field_optional_on_create(): void
    {
        $field = Attribute::make('value')->requiredOnCreate();

        $this->assertSame(['value' => ['Required' => []]], $this->failures($field, []));
        $this->assertSame([], $this->failures($field->removeRule('required'), []));
    }

    public static function nullableFields(): array
    {
        return [
            'type rule' => [Str::class, ['String']],
            'no other rule' => [Attribute::class, []],
        ];
    }

    /**
     * @param class-string<Attribute> $class
     */
    #[Test]
    #[DataProvider('nullableFields')]
    public function removing_nullable_leaves_null_to_the_other_rules(string $class, array $failedRules): void
    {
        $field = $class::make('value')->nullable();

        $this->assertAccepted($field, null);
        $this->assertSame($failedRules, $this->failedRules($field->removeRule('nullable'), null));
    }

    public static function differentRules(): array
    {
        return [
            'name with the same prefix' => ['min_digits:5', 'min', '123'],
            'another second parameter' => [fn (): Unique => Rule::unique('users', 'email'), 'unique:users,id', 'taken'],
            'parameter at another position' => ['between:1,5', 'between:5', 'abcdef'],
            'parameters in another order' => ['in:a,b', 'in:b,a', 'c'],
            'more parameters than the rule has' => ['in:a', 'in:a,b', 'c'],
            'part of a regex containing commas' => ['regex:/^[a-z]{1,3}$/', 'regex:3}$/', 'abcd'],
            'constraint of a fluent rule' => [fn () => Rule::numeric()->max(3), 'max', '10'],
            'constraint of a conditional rule' => [fn () => Rule::when(true, 'max:3'), 'max', 'abcd'],
            'name an enum rule is cast to' => [fn (): Enum => Rule::enum(Status::class), 'in', 'closed'],
            'rule object that is not stringable' => [fn () => new RejectingRule, 'max', 'abcd'],
            'closure validation rule' => [fn () => fn ($attribute, $value, $fail) => $fail('Rejected.'), 'max', 'abcd'],
        ];
    }

    #[Test]
    #[DataProvider('differentRules')]
    public function keeps_a_rule_that_does_not_match(string|Closure $rule, string $remove, string $value): void
    {
        $this->assertRejected(Attribute::make('value')->rule($rule)->removeRule($remove), $value, takenColumn: 'email');
    }

    public static function arrayRules(): array
    {
        return [
            'date' => [['after', new DateTime('2020-01-01')], 'after:2021-01-01', false],
            'date, by name' => [['after', new DateTime('2020-01-01')], 'after', true],
            'enum case' => [['required_if', 'status', Status::Open], 'required_if:status,x', false],
            'enum case, by the parameter before it' => [['required_if', 'status', Status::Open], 'required_if:status', true],
            'enum case, by the parameter after it' => [['in', Status::Open, 'a'], 'in:a', false],
            'nested array' => [['in', ['a']], 'in:Array', false],
        ];
    }

    #[Test]
    #[DataProvider('arrayRules')]
    public function matches_only_parameters_that_have_a_string_form(array $rule, string $remove, bool $matches): void
    {
        $field = Attribute::make('value')->rules([$rule], true)->removeRule($remove);

        $this->assertSame($matches ? [] : [$rule], $this->evaluatedRules($field));
    }

    public static function fluentRules(): array
    {
        return [
            'date' => [fn () => Rule::date()->format('Y-m-d')->after('2020-01-01'), 'date_format', '01/01/2019', ['DateFormat', 'After']],
            'array' => [fn () => Rule::array(['a']), 'array', ['b' => 1], ['Array']],
            'string' => [fn () => Rule::string(), 'string', 123, ['String']],
            'numeric' => [fn () => Rule::numeric(), 'numeric', 'abcd', ['Numeric']],
        ];
    }

    #[Test]
    #[DataProvider('fluentRules')]
    public function does_not_match_a_fluent_rule_by_name(Closure $rule, string $name, mixed $value, array $failedRules): void
    {
        $field = Attribute::make('value')->rule($rule)->removeRule($name);

        $this->assertSame($failedRules, $this->failedRules($field, $value));
    }

    #[Test]
    public function a_closure_that_returns_no_rule_matches_nothing(): void
    {
        $field = Attribute::make('value')->rule(fn () => null)->rule('max:3')->replaceRule('max', 'max:5');

        $this->assertSame([null, 'max:5'], $this->evaluatedRules($field));
    }

    #[Test]
    public function matches_a_rule_object_passed_directly_by_name_only(): void
    {
        $field = Attribute::make('value')->rule(Rule::in(['a', 'b']))->removeRule(In::class);

        $this->assertRejected($field, 'abcd');
        $this->assertAccepted($field->removeRule('in'), 'abcd');
    }

    #[Test]
    public function matches_a_rule_object_set_through_rules_by_class(): void
    {
        $field = Attribute::make('value')->rules([Rule::in(['a', 'b'])], true);

        $this->assertRejected($field, 'abcd');
        $this->assertAccepted($field->removeRule(In::class), 'abcd');
    }

    #[Test]
    public function does_not_list_a_rule_that_is_removed_or_replaced_everywhere(): void
    {
        $field = Attribute::make('value')->rule('max:80')->replaceRule('max', 'max:200');

        $this->assertSame(['max:200'], array_column($field->getRules(), 'rule'));
        $this->assertSame([], $field->removeRule('max')->getRules());
    }

    #[Test]
    public function removes_only_the_unique_rule_with_the_given_parameters(): void
    {
        $field = Attribute::make('value')
            ->unique('tags', 'slug')
            ->unique('tags', 'name')
            ->removeRule('unique:tags,slug');

        $this->assertAccepted($field, 'general', takenColumn: 'slug');
        $this->assertRejected($field, 'general', takenColumn: 'name');
    }

    #[Test]
    public function keeps_a_rule_registered_after_the_removal(): void
    {
        $field = Attribute::make('value')->rule('max:3')->removeRule('max')->rule('max:5');

        $this->assertAccepted($field, 'abcde');
        $this->assertRejected($field, 'abcdef');
    }

    #[Test]
    public function removes_a_rule_only_where_the_condition_holds(): void
    {
        $field = Attribute::make('value')
            ->rule('max:3')
            ->removeRule('max', fn (Context $context) => $context->creating());

        $this->assertAccepted($field, 'abcd', Create::make());
        $this->assertRejected($field, 'abcd', Update::make());
    }

    #[Test]
    public function calls_a_closure_rule_once_and_only_where_its_condition_holds(): void
    {
        $calls = 0;
        $rule = $this->counting('max:3', $calls);

        $this->assertAccepted(Attribute::make('value')->rule($rule, false)->removeRule('max'), 'abcd');
        $this->assertSame(0, $calls);

        $this->assertRejected(Attribute::make('value')->rule($rule)->removeRule('max', false), 'abcd');
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function replaces_a_rule_only_where_the_condition_holds(): void
    {
        $field = Attribute::make('value')
            ->rule('max:3')
            ->replaceRule('max', 'max:5', fn (Context $context) => $context->updating());

        $this->assertRejected($field, 'abcd', Create::make());
        $this->assertAccepted($field, 'abcde', Update::make());
        $this->assertRejected($field, 'abcdef', Update::make());
    }

    #[Test]
    public function passes_the_model_to_the_condition(): void
    {
        $field = Attribute::make('value')->rule('max:3');

        $this->assertRejected($field->removeRule('max', fn (Context $context, stdClass $model) => $model !== $context->model), 'abcd');
        $this->assertAccepted($field->removeRule('max', fn (Context $context, stdClass $model) => $model === $context->model), 'abcd');
    }

    #[Test]
    public function passes_the_context_to_a_replacement_closure(): void
    {
        foreach (['max:3', fn () => 'max:3'] as $rule) {
            $field = Attribute::make('value')
                ->rule($rule)
                ->replaceRule('max', fn (Context $context) => $context->creating() ? 'max:5' : 'max:4');

            $this->assertSame(['max:5'], $this->evaluatedRules($field, Create::make()));
            $this->assertSame(['max:4'], $this->evaluatedRules($field, Update::make()));
        }
    }

    #[Test]
    public function a_replacement_keeps_the_position_and_condition_of_the_replaced_rule(): void
    {
        foreach (['integer', fn () => 'integer'] as $rule) {
            $field = Attribute::make('value')
                ->rule($rule, fn (Context $context) => $context->creating())
                ->rule('max:3')
                ->replaceRule('integer', 'date');

            $this->assertSame(['Date', 'Max'], $this->failedRules($field, 'abcd', Create::make()));
            $this->assertSame(['Max'], $this->failedRules($field, 'abcd', Update::make()));
        }
    }

    #[Test]
    public function a_rule_added_after_a_removal_goes_last_and_applies_everywhere(): void
    {
        $field = Attribute::make('value')
            ->rule('integer', fn (Context $context) => $context->creating())
            ->rule('max:3')
            ->removeRule('integer')
            ->rule('date');

        $this->assertSame(['Max', 'Date'], $this->failedRules($field, 'abcd', Create::make()));
        $this->assertSame(['Max', 'Date'], $this->failedRules($field, 'abcd', Update::make()));
    }

    #[Test]
    public function replaces_every_matching_rule_under_its_own_condition(): void
    {
        $field = Attribute::make('value')
            ->rule('max:3', fn (Context $context) => $context->creating())
            ->rule(fn () => 'max:5', fn (Context $context) => $context->updating())
            ->replaceRule('max', 'max:4');

        foreach ([Create::make(), Update::make()] as $endpoint) {
            $this->assertAccepted($field, 'abcd', $endpoint);
            $this->assertRejected($field, 'abcde', $endpoint);
        }

        $this->assertAccepted($field, 'abcde', Show::make());
    }

    #[Test]
    public function replaces_a_closure_rule_with_another_closure(): void
    {
        $field = Attribute::make('value')
            ->unique('tags', 'slug')
            ->replaceRule('unique', fn () => Rule::unique('tags', 'name'));

        $this->assertAccepted($field, 'general', takenColumn: 'slug');
        $this->assertRejected($field, 'general', takenColumn: 'name');
    }

    #[Test]
    public function changes_nothing_when_no_rule_matches(): void
    {
        foreach (['min:3', fn () => 'min:3'] as $rule) {
            $field = Attribute::make('value')->rule($rule)->removeRule('max')->replaceRule('max', 'max:5');

            $this->assertAccepted($field, 'abcdef');
            $this->assertRejected($field, 'ab');
        }
    }

    #[Test]
    public function a_replacement_can_be_replaced_and_removed(): void
    {
        $field = Attribute::make('value')
            ->rule(fn () => 'max:3')
            ->replaceRule('max', 'max:5')
            ->replaceRule('max:5', 'max:4');

        $this->assertAccepted($field, 'abcd');
        $this->assertRejected($field, 'abcde');
        $this->assertAccepted($field->removeRule('max'), 'abcde');
    }

    public static function chainedReplacements(): array
    {
        return [
            'both apply' => [true, true, 'max:5'],
            'only the first applies' => [true, false, 'max:4'],
            'the second finds nothing to replace' => [false, true, 'max:3'],
        ];
    }

    #[Test]
    #[DataProvider('chainedReplacements')]
    public function conditional_replacements_chain_in_the_order_they_were_registered(bool $first, bool $second, string $expected): void
    {
        $field = Attribute::make('value')
            ->rule('max:3')
            ->replaceRule('max:3', 'max:4', fn () => $first)
            ->replaceRule('max:4', 'max:5', fn () => $second);

        $this->assertSame([$expected], $this->evaluatedRules($field));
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

    public static function removalsAfterAReplacement(): array
    {
        return [
            'original, replaced' => [true, 'max', ['min:3']],
            'original, not replaced' => [false, 'max', []],
            'replacement, replaced' => [true, 'min', []],
            'replacement, not replaced' => [false, 'min', ['max:3']],
        ];
    }

    #[Test]
    #[DataProvider('removalsAfterAReplacement')]
    public function removes_a_conditionally_replaced_rule_by_what_it_is_when_validating(bool $replaced, string $remove, array $expected): void
    {
        $field = Attribute::make('value')
            ->rule('max:3')
            ->replaceRule('max', 'min:3', fn () => $replaced)
            ->removeRule($remove);

        $this->assertSame($expected, $this->evaluatedRules($field));
    }

    #[Test]
    public function does_not_amend_the_rules_set_after_it(): void
    {
        foreach ([true, fn () => true] as $condition) {
            $field = Attribute::make('value')
                ->rule(fn () => 'max:3')
                ->replaceRule('max', 'max:4', $condition)
                ->rules([fn () => 'max:5'], true, override: false);

            $this->assertSame(['max:4', 'max:5'], $this->evaluatedRules($field));
            $this->assertSame(['max:6'], $this->evaluatedRules($field->rules([fn () => 'max:6'], true)));
        }
    }

    #[Test]
    public function evaluates_a_rule_that_does_not_match_once(): void
    {
        $ruleCalls = $conditionCalls = $amendConditionCalls = 0;
        $field = Attribute::make('value')
            ->rule($this->counting('min:3', $ruleCalls), $this->counting(true, $conditionCalls))
            ->replaceRule('max', 'max:5', $this->counting(true, $amendConditionCalls))
            ->removeRule('max', $this->counting(true, $amendConditionCalls));

        $this->assertRejected($field, 'ab');
        $this->assertSame([1, 1, 0], [$ruleCalls, $conditionCalls, $amendConditionCalls]);
    }

    public static function changingResults(): array
    {
        return [
            'rule that matches at first' => [self::alternating('max:3', 'min:3'), true, true, 'max:5'],
            'rule that matches later' => [self::alternating('min:3', 'max:3'), true, true, 'min:3'],
            'condition of the rule' => [fn () => 'max:3', self::alternating(true, false), true, 'max:5'],
            'replacement condition that holds at first' => ['max:3', true, self::alternating(true, false), 'max:5'],
            'replacement condition that holds later' => ['max:3', true, self::alternating(false, true), 'max:3'],
        ];
    }

    #[Test]
    #[DataProvider('changingResults')]
    public function applies_either_the_rule_or_its_replacement(string|Closure $rule, bool|Closure $condition, bool|Closure $replaceCondition, string $expected): void
    {
        $field = Attribute::make('value')->rule($rule, $condition)->replaceRule('max', 'max:5', $replaceCondition);

        $this->assertSame([$expected], $this->evaluatedRules($field));
    }

    #[Test]
    public function decides_a_condition_once_for_all_matching_rules_in_each_validation(): void
    {
        $calls = 0;
        $field = Attribute::make('value')
            ->rule('max:3')
            ->rule(fn () => 'max:4')
            ->replaceRule('max', 'max:5', function () use (&$calls) {
                return ++$calls === 1;
            });

        $this->assertSame(['max:5', 'max:5'], $this->evaluatedRules($field));
        $this->assertSame(1, $calls);

        $this->assertSame(['max:3', 'max:4'], $this->evaluatedRules($field));
        $this->assertSame(2, $calls);
    }

    public static function rulesWithCallback(): array
    {
        return [
            'required if' => [RequiredIf::class, true, 'required'],
            'required unless' => [RequiredUnless::class, false, 'required'],
            'exclude if' => [ExcludeIf::class, true, 'exclude'],
            'exclude unless' => [ExcludeUnless::class, false, 'exclude'],
            'prohibited if' => [ProhibitedIf::class, true, 'prohibited'],
            'prohibited unless' => [ProhibitedUnless::class, false, 'prohibited'],
        ];
    }

    #[Test]
    #[DataProvider('rulesWithCallback')]
    public function runs_the_callback_of_a_rule_object_at_most_once(string $class, bool $result, string $name): void
    {
        foreach (['max' => $name, $name => 'max:3', $class => 'max:3'] as $replace => $expected) {
            $calls = 0;
            $callback = $this->counting($result, $calls);
            $rule = new $class($callback);
            $field = Attribute::make('value')->rules([$rule], true)->replaceRule($replace, 'max:3');

            $this->assertSame([$expected], array_map(strval(...), $this->evaluatedRules($field)));
            $this->assertLessThanOrEqual(1, $calls, "Replacing $replace");

            // A match by class doesn't need the result.
            if ($replace !== $class) {
                $this->assertSame(1, $calls, "Replacing $replace");
            }

            $this->assertSame($callback, $rule->condition);
        }
    }

    #[Test]
    public function runs_the_callback_of_a_replacement_once(): void
    {
        $calls = 0;
        $replacement = Rule::requiredIf($this->counting(true, $calls));
        $field = Attribute::make('value')
            ->rule(fn () => 'max:3')
            ->replaceRule('max', fn () => $replacement)
            ->removeRule('min');

        $this->assertSame(['Required'], $this->failedRules($field, null));
        $this->assertSame(1, $calls);
    }

    private function counting(mixed $result, int &$calls): Closure
    {
        return function () use ($result, &$calls) {
            $calls++;

            return $result;
        };
    }

    private static function alternating(mixed $first, mixed $second): Closure
    {
        $calls = 0;

        return function () use ($first, $second, &$calls) {
            return $calls++ % 2 ? $second : $first;
        };
    }

    private function evaluatedRules(Attribute $field, ?Endpoint $endpoint = null): array
    {
        return $field->getValidationRules($this->context($endpoint))[$field->name];
    }

    private function assertAccepted(Attribute $field, mixed $value, ?Endpoint $endpoint = null, ?string $takenColumn = null): void
    {
        $this->assertSame([], $this->failedRules($field, $value, $endpoint, $takenColumn));
    }

    private function assertRejected(Attribute $field, mixed $value, ?Endpoint $endpoint = null, ?string $takenColumn = null): void
    {
        $this->assertNotSame([], $this->failedRules($field, $value, $endpoint, $takenColumn));
    }

    /**
     * @return string[]
     */
    private function failedRules(Attribute $field, mixed $value, ?Endpoint $endpoint = null, ?string $takenColumn = null): array
    {
        return array_keys($this->failures($field, [$field->name => $value], $endpoint, $takenColumn)[$field->name] ?? []);
    }

    /**
     * @return array<string, array<string, array>> parameters by attribute and failed rule
     */
    private function failures(Attribute $field, array $data, ?Endpoint $endpoint = null, ?string $takenColumn = null): array
    {
        $presenceVerifier = m::mock(PresenceVerifierInterface::class);
        $presenceVerifier->allows('getCount')->andReturnUsing(
            fn (string $table, string $column) => $column === $takenColumn ? 1 : 0
        );

        $factory = new Factory(new Translator(new ArrayLoader(), 'en'));
        $factory->setPresenceVerifier($presenceVerifier);

        $validator = $factory->make($data, $field->getValidationRules($this->context($endpoint)));

        $validator->passes();

        return $validator->failed();
    }

    private function context(?Endpoint $endpoint): Context
    {
        return (new Context(new JsonApi(), new ServerRequest()))
            ->withEndpoint($endpoint ?? Create::make())
            ->withModel(new stdClass);
    }
}

class RejectingRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $fail('Rejected.');
    }
}

enum Status: string
{
    case Open = 'open';
}
