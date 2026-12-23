<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api\Schema;

use Closure;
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
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\StringRule;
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
            'parameters in another order' => ['in:a,b', 'in:b,a'],
            'some of the parameters' => ['in:a,b,c', 'in:b'],
            'regex containing commas' => ['regex:/^[a-z]{1,3}$/', 'regex:/^[a-z]{1,3}$/'],
            'name of a rule object' => [fn () => Rule::in(['a', 'b']), 'in:b'],
            'class of a rule object' => [fn () => new RejectingRule, RejectingRule::class],
            'name of an array rule' => [fn () => ['max', 3], 'max:3'],
            'class of a fluent numeric rule' => [fn () => Rule::numeric()->max(3), Numeric::class],
            'class of a fluent date rule' => [fn () => Rule::date()->format('Y-m-d')->after('2020-01-01'), Date::class],
            'class of a fluent array rule' => [fn () => Rule::array(['a'])->max(1), ArrayRule::class],
            'class of a fluent string rule' => [fn () => Rule::string()->max(3), StringRule::class],
            'class of a conditional rule' => [fn () => Rule::when(true, 'max:3'), ConditionalRules::class],
        ];
    }

    #[Test]
    #[DataProvider('matchingRules')]
    public function removes_a_matching_rule(string|Closure $rule, string $remove): void
    {
        $field = Attribute::make('value')->rule($rule);

        $this->assertRejected($field, 'abcd');
        $this->assertAccepted($field->removeRule($remove), 'abcd');
    }

    #[Test]
    public function removing_the_type_rule_removes_the_only_type_check(): void
    {
        $field = Str::make('value');

        $this->assertRejected($field, 123);
        $this->assertAccepted($field->removeRule('string'), 123);
    }

    public static function differentRules(): array
    {
        return [
            'name with the same prefix' => ['min_digits:5', 'min', '123'],
            'one parameter missing' => ['in:a,b', 'in:a,c', 'c'],
            'part of a regex containing commas' => ['regex:/^[a-z]{1,3}$/', 'regex:3}$/', 'abcd'],
            'constraint of a fluent rule' => [fn () => Rule::numeric()->max(3), 'max', '10'],
            'constraint of a conditional rule' => [fn () => Rule::when(true, 'max:3'), 'max', 'abcd'],
            'rule object that is not stringable' => [fn () => new RejectingRule, 'max', 'abcd'],
            'closure validation rule' => [fn () => fn ($attribute, $value, $fail) => $fail('Rejected.'), 'max', 'abcd'],
        ];
    }

    #[Test]
    #[DataProvider('differentRules')]
    public function keeps_a_rule_that_does_not_match(string|Closure $rule, string $remove, string $value): void
    {
        $this->assertRejected(Attribute::make('value')->rule($rule)->removeRule($remove), $value);
    }

    public static function fluentRules(): array
    {
        return [
            'date' => [fn () => Rule::date()->format('Y-m-d')->after('2020-01-01'), 'date_format', '01/01/2019', ['DateFormat', 'After']],
            'array' => [fn () => Rule::array(['a'])->max(1), 'array', ['b' => 1, 'c' => 2], ['Array', 'Max']],
            'string' => [fn () => Rule::string(), 'string', 123, ['String']],
            'numeric' => [fn () => Rule::numeric(), 'numeric', 'abcd', ['Numeric']],
        ];
    }

    #[Test]
    #[DataProvider('fluentRules')]
    public function does_not_match_a_fluent_rule_by_name(Closure $rule, string $name, mixed $value, array $failedRules): void
    {
        $removed = Attribute::make('value')->rule($rule)->removeRule($name);
        $replaced = Attribute::make('value')->rule($rule)->replaceRule($name, 'nullable');

        $this->assertSame($failedRules, $this->failedRules($removed, $value));
        $this->assertSame($failedRules, $this->failedRules($replaced, $value));
    }

    #[Test]
    public function a_closure_that_returns_no_rule_matches_nothing(): void
    {
        $field = Attribute::make('value')->rule(fn () => null)->rule('max:3')->replaceRule('max', 'max:5');

        $this->assertSame([null, 'max:5'], array_values($field->getValidationRules($this->context())['value']));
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
    public function matches_parameters_regardless_of_their_position(): void
    {
        $field = Attribute::make('value')->unique('users', 'email');

        $this->assertRejected($field, 'taken', takenColumn: 'email');
        $this->assertAccepted($field->removeRule('unique:users,id'), 'taken', takenColumn: 'email');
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
    public function calls_a_closure_rule_for_matching_only_where_both_conditions_hold(): void
    {
        $calls = 0;
        $rule = function () use (&$calls) {
            $calls++;

            return 'max:3';
        };

        $this->assertAccepted(Attribute::make('value')->rule($rule, false)->removeRule('max'), 'abcd');
        $this->assertSame(0, $calls);

        $this->assertRejected(Attribute::make('value')->rule($rule)->removeRule('max', false), 'abcd');
        $this->assertSame(1, $calls, 'Only the validation itself should have called the rule.');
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
        $field = Attribute::make('value')
            ->rule('max:3')
            ->removeRule('max', fn (Context $context, stdClass $model) => $model === $context->model);

        $this->assertAccepted($field, 'abcd', Create::make());
        $this->assertAccepted($field, 'abcd', Update::make());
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

    private function assertAccepted(Attribute $field, mixed $value, ?Endpoint $endpoint = null, ?string $takenColumn = null): void
    {
        $this->assertSame([], $this->failedRules($field, $value, $endpoint, $takenColumn));
    }

    private function assertRejected(Attribute $field, mixed $value, ?Endpoint $endpoint = null, ?string $takenColumn = null): void
    {
        $this->assertNotSame([], $this->failedRules($field, $value, $endpoint, $takenColumn));
    }

    /**
     * @return string[] the names of the rules the value fails, in validation order.
     */
    private function failedRules(Attribute $field, mixed $value, ?Endpoint $endpoint = null, ?string $takenColumn = null): array
    {
        $presenceVerifier = m::mock(PresenceVerifierInterface::class);
        $presenceVerifier->allows('getCount')->andReturnUsing(
            fn (string $table, string $column) => $column === $takenColumn ? 1 : 0
        );

        $factory = new Factory(new Translator(new ArrayLoader(), 'en'));
        $factory->setPresenceVerifier($presenceVerifier);

        $validator = $factory->make([$field->name => $value], $field->getValidationRules($this->context($endpoint)));

        $validator->passes();

        return array_keys($validator->failed()[$field->name] ?? []);
    }

    private function context(?Endpoint $endpoint = null): Context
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
