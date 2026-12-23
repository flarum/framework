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
     * An amendment without a `replacement` removes the rule. `$rules` entries refer to these by
     * index in `amendments`.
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

        $rules = array_map(function ($rule) use ($condition) {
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
     * Stop a rule that core or another extension put on this field from applying.
     *
     * A rule can be matched in three ways:
     * - by its name: `max`
     * - by its name and any of its parameters, whatever their position: `required_without:token`
     *   also matches `required_without:token,nickname`, and `unique:users,id` matches a unique
     *   rule on another column, as that carries its ID column (`unique:users,email,NULL,id`).
     * - by the class of a rule object that a closure returns or that was set through `rules()`:
     *   `Password::class`. Objects without a string form (`Rule::email()`, `Rule::file()`, …) and
     *   `Rule::enum()` match this way only. `in()` and `notIn()` store their rule as a string, as
     *   does `rule()` when given an object that can be cast to one, such as `Rule::exists()`, so
     *   match those by name.
     *
     * Fluent rules (`Rule::array()`, `Rule::date()`, `Rule::numeric()`, `Rule::string()`) and
     * conditional ones (`Rule::when()`) can hold several constraints. As an object they match by
     * class only: neither `numeric` nor `max` matches `Rule::numeric()->max(3)`, and removing it
     * drops both.
     *
     * Every matching rule registered so far is affected. If none matches, nothing happens.
     * A closure validation rule has no name, so it can't be singled out.
     *
     * Removing a type rule such as `string` or `integer` removes the field's only type check.
     *
     * @param bool|callable $condition where to remove the rule, evaluated when validating like the condition of `rule()`.
     */
    public function removeRule(string $rule, bool|callable $condition = true): static
    {
        return $this->amendRules($rule, $condition);
    }

    /**
     * Replace a rule that core or another extension put on this field.
     *
     * The replacement keeps the position and the condition of the rule it replaces, whereas
     * `removeRule()` followed by `rule()` adds the new rule at the end, without the old condition.
     *
     * If no rule matches, the replacement is not applied either. For a limit your extension
     * depends on, use `removeRule()` and `rule()`.
     *
     * Return a fluent rule from a closure (`fn () => Rule::numeric()->max(200)`): passed directly,
     * it is cast to one string that Laravel doesn't split into its constraints.
     *
     * @see self::removeRule() for how rules are matched.
     */
    public function replaceRule(string $rule, string|callable $replacement, bool|callable $condition = true): static
    {
        return $this->amendRules($rule, $condition, $replacement);
    }

    /**
     * A rule whose removal or replacement is only decided when validating is listed with its
     * original rule and condition. Adding these entries again from their `rule` and `condition`
     * loses such a pending removal or replacement.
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
        return $this->required(fn (Context $context) => $context->creating());
    }

    public function requiredOnUpdate(): static
    {
        return $this->required(fn (Context $context) => $context->updating());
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
        return $this->requiredWith($fields, fn (Context $context) => $context->creating());
    }

    public function requiredOnUpdateWith(array $fields): static
    {
        return $this->requiredWith($fields, fn (Context $context) => $context->updating());
    }

    public function requiredOnCreateWithout(array $fields): static
    {
        return $this->requiredWithout($fields, fn (Context $context) => $context->creating());
    }

    public function requiredOnUpdateWithout(array $fields): static
    {
        return $this->requiredWithout($fields, fn (Context $context) => $context->updating());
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

        return $name === $searchName && ! array_diff($searchParameters, $parameters);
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
