<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Schema\Concerns;

use Flarum\Api\Context;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use Illuminate\Validation\Rules\StringRule;
use Illuminate\Validation\ValidationRuleParser;
use Stringable;

trait HasValidationRules
{
    /**
     * @var array<array{rule: string|callable, condition: bool|callable, amendments?: list<int>}>
     */
    protected array $rules = [];

    /**
     * Removals (without a `replacement`) and replacements, referred to by index in `$rules`.
     *
     * @var list<array{search: string, replacement: string|callable|null, condition: bool|callable}>
     */
    protected array $ruleAmendments = [];

    /**
     * @var string[]
     */
    protected array $validationMessages = [];

    /**
     * @var string[]
     */
    protected array $validationAttributes = [];

    public function rules(array|string $rules, bool|callable $condition, bool $override = true): static
    {
        if (is_string($rules)) {
            $rules = explode('|', $rules);
        }

        $rules = array_map(function ($rule) use ($condition): array {
            return compact('rule', 'condition');
        }, $rules);

        $this->rules = $override ? $rules : array_merge($this->rules, $rules);

        return $this;
    }

    public function validationMessages(array $messages): static
    {
        $this->validationMessages = array_merge($this->validationMessages, $messages);

        return $this;
    }

    public function validationAttributes(array $attributes): static
    {
        $this->validationAttributes = array_merge($this->validationAttributes, $attributes);

        return $this;
    }

    public function rule(string|callable $rule, bool|callable $condition = true): static
    {
        $this->rules[] = compact('rule', 'condition');

        return $this;
    }

    /**
     * Remove every matching rule added to this field so far. Rules added later still apply.
     *
     * Matches by name (`max`), name and leading parameters in order (`unique:users`) or class
     * (`Password::class`). The whole rule is removed: `in:a` removes all of `in:a,b`, not just the
     * value `a`.
     *
     * A rule object that a closure returns or that `rules()` received stays an object. As objects,
     * `Rule::email()`, `Rule::file()`, `Rule::enum()`, fluent type rules (`Rule::numeric()->max(3)`)
     * and conditional rules (`Rule::when()`) match by class only.
     *
     * A stringable rule object passed directly to `rule()` is stored as a string and matches by name
     * only (`Rule::enum()` as `in`), as do the rules of `in()` and `notIn()`.
     *
     * Removing a type rule such as `string` or `integer` removes the field's only type check.
     * Removing `nullable` drops only that rule: a type rule then rejects null, a field without one
     * may accept it.
     *
     * @param bool|callable $condition evaluated with the context and the model when validating, as in `rule()`.
     */
    public function removeRule(string $rule, bool|callable $condition = true): static
    {
        return $this->amendRules($rule, $condition);
    }

    /**
     * Replace every matching rule added to this field so far.
     *
     * The replacement takes over the position and the condition of the rule it replaces. If no rule
     * matches, it is not added: use `removeRule()` and `rule()` for a rule that must always apply.
     *
     * A closure gets the context and the model and returns the rule. Return a rule object from a
     * closure, as with `rule()`: passed directly, it is refused or cast to a string, which can lose
     * or break its constraints.
     *
     * @see self::removeRule() for how rules are matched.
     */
    public function replaceRule(string $rule, string|callable $replacement, bool|callable $condition = true): static
    {
        return $this->amendRules($rule, $condition, $replacement);
    }

    /**
     * Removals and replacements that can only be decided when validating are not applied here, but
     * in `getValidationRules()`. Rebuilding the rules from these entries loses them.
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function getValidationRules(Context $context): array
    {
        $rules = [];
        $amendmentApplies = [];

        foreach ($this->rules as $entry) {
            if (! $this->evaluate($context, $entry['condition'])) {
                continue;
            }

            $rule = $this->evaluate($context, $entry['rule']);

            foreach ($entry['amendments'] ?? [] as $index) {
                $amendment = $this->ruleAmendments[$index];
                $rule = $this->settleCallback($rule);

                if (! $this->ruleMatches($rule, $amendment['search'])) {
                    continue;
                }

                $amendmentApplies[$index] ??= (bool) $this->evaluate($context, $amendment['condition']);

                if (! $amendmentApplies[$index]) {
                    continue;
                }

                if ($amendment['replacement'] === null) {
                    continue 2;
                }

                $rule = $this->evaluate($context, $amendment['replacement']);
            }

            $rules[] = $rule;
        }

        return [
            $this->name => $rules
        ];
    }

    public function getValidationMessages(Context $context): array
    {
        return $this->validationMessages;
    }

    public function getValidationAttributes(Context $context): array
    {
        return $this->validationAttributes;
    }

    public function required(bool|callable $condition = true): static
    {
        return $this->rule('required', $condition);
    }

    public function requiredOnCreate(): static
    {
        return $this->required(fn (Context $context): bool => $context->creating());
    }

    public function requiredOnUpdate(): static
    {
        return $this->required(fn (Context $context): bool => $context->updating());
    }

    public function requiredWith(array $fields, bool|callable $condition): static
    {
        return $this->rule('required_with:'.implode(',', $fields), $condition);
    }

    public function requiredWithout(array $fields, bool|callable $condition): static
    {
        return $this->rule('required_without:'.implode(',', $fields), $condition);
    }

    public function requiredOnCreateWith(array $fields): static
    {
        return $this->requiredWith($fields, fn (Context $context): bool => $context->creating());
    }

    public function requiredOnUpdateWith(array $fields): static
    {
        return $this->requiredWith($fields, fn (Context $context): bool => $context->updating());
    }

    public function requiredOnCreateWithout(array $fields): static
    {
        return $this->requiredWithout($fields, fn (Context $context): bool => $context->creating());
    }

    public function requiredOnUpdateWithout(array $fields): static
    {
        return $this->requiredWithout($fields, fn (Context $context): bool => $context->updating());
    }

    public function unique(string $table, string $column, bool $ignorable = false, bool|callable $condition = true): static
    {
        return $this->rule(function (Context $context) use ($table, $column, $ignorable) {
            $rule = Rule::unique($table, $column);

            if ($ignorable && ($modelId = $context->model?->getKey())) {
                $rule = $rule->ignore($modelId, $context->model->getKeyName());
            }

            return $rule;
        }, $condition);
    }

    public function in(array $values, bool|callable $condition = true): static
    {
        return $this->rule(Rule::in($values), $condition);
    }

    public function notIn(array $values, bool|callable $condition = true): static
    {
        return $this->rule(Rule::notIn($values), $condition);
    }

    public function items(int $count, bool|callable $condition = true): static
    {
        return $this->rule("size:$count", $condition);
    }

    protected function amendRules(string $search, bool|callable $condition, string|callable|null $replacement = null): static
    {
        $index = count($this->ruleAmendments);
        $this->ruleAmendments[] = compact('search', 'replacement', 'condition');

        $rules = [];

        foreach ($this->rules as $entry) {
            // What a closure returns or a pending amendment leaves is only known when validating.
            if (is_string($entry['rule']) && empty($entry['amendments'])) {
                if (! $this->ruleMatches($entry['rule'], $search)) {
                    $rules[] = $entry;

                    continue;
                }

                if ($condition === true) {
                    if ($replacement !== null) {
                        $rules[] = ['rule' => $replacement, 'condition' => $entry['condition']];
                    }

                    continue;
                }
            }

            $entry['amendments'][] = $index;
            $rules[] = $entry;
        }

        $this->rules = $rules;

        return $this;
    }

    protected function ruleMatches(mixed $rule, string $search): bool
    {
        if ($rule instanceof $search) {
            return true;
        }

        // These can hold several constraints, so matching one by name could drop the others.
        if ($rule instanceof ArrayRule || $rule instanceof Date || $rule instanceof Numeric || $rule instanceof StringRule) {
            return false;
        }

        if (! is_string($rule) && ! is_array($rule) && ! $rule instanceof Stringable) {
            return false;
        }

        [$name, $parameters] = ValidationRuleParser::parse($rule);
        [$searchName, $searchParameters] = ValidationRuleParser::parse($search);

        $parameters = array_filter($parameters, fn (mixed $parameter): bool => is_scalar($parameter) || $parameter instanceof Stringable);

        return $name === $searchName && ! array_diff_assoc($searchParameters, $parameters);
    }

    protected function settleCallback(mixed $rule): mixed
    {
        $hasCallback = $rule instanceof RequiredIf || $rule instanceof RequiredUnless
            || $rule instanceof ExcludeIf || $rule instanceof ExcludeUnless
            || $rule instanceof ProhibitedIf || $rule instanceof ProhibitedUnless;

        if (! $hasCallback || ! is_callable($rule->condition)) {
            return $rule;
        }

        // Every string cast runs the callback, and both matching by name and Laravel cast the rule.
        $settled = clone $rule;
        $settled->condition = (bool) call_user_func($rule->condition);

        return $settled;
    }

    protected function evaluate(Context $context, mixed $callback): mixed
    {
        if (is_string($callback) || ! is_callable($callback)) {
            return $callback;
        }

        return $callback($context, $context->model);
    }
}
