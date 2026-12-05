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

trait HasValidationRules
{
    /**
     * @var array<array{rule: string|callable, condition: bool|callable}>
     */
    protected array $rules = [];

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
     * Removes string rules by name (`required_without`, any parameters) or exactly (`required_without:token`).
     */
    public function removeRule(string $rule): static
    {
        $this->rules = array_values(array_filter(
            $this->rules,
            fn (array $registered) => ! is_string($registered['rule'])
                || ($registered['rule'] !== $rule && ! str_starts_with($registered['rule'], "$rule:"))
        ));

        return $this;
    }

    public function getRules(): array
    {
        return $this->rules;
    }

    public function getValidationRules(Context $context): array
    {
        return [
            $this->name => array_column($this->getEvaluatedRules($context), 'rule'),
        ];
    }

    /**
     * The rules that apply in this context, each marked `computed` when a closure
     * produced it (`->rule(fn () => ...)`, `->unique()`) rather than being registered
     * as a literal string or rule object.
     *
     * @return list<array{rule: mixed, computed: bool}>
     */
    public function getEvaluatedRules(Context $context): array
    {
        $evaluated = [];

        foreach ($this->rules as $rule) {
            if (! $this->evaluate($context, $rule['condition'])) {
                continue;
            }

            $evaluated[] = [
                'rule' => $this->evaluate($context, $rule['rule']),
                'computed' => ! is_string($rule['rule']) && is_callable($rule['rule']),
            ];
        }

        return $evaluated;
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

    protected function evaluate(Context $context, mixed $callback): mixed
    {
        if (is_string($callback) || ! is_callable($callback)) {
            return $callback;
        }

        return $callback($context, $context->model);
    }
}
