<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Schema\Concerns;

use Closure;
use Flarum\Api\Context;

trait FlarumField
{
    use HasValidationRules;

    /**
     * Kept here because `->schema([...])` replaces `$schema`.
     *
     * @var array<string, mixed>
     */
    protected array $ui = [];

    /** The default if it isn't a closure, recorded because json-api-server wraps every default in one. */
    protected mixed $staticDefault = null;

    protected bool $hasStaticDefault = false;

    public function default(mixed $default): static
    {
        $this->hasStaticDefault = ! $default instanceof Closure;
        $this->staticDefault = $this->hasStaticDefault ? $default : null;

        return parent::default($default);
    }

    public function hasStaticDefault(): bool
    {
        return $this->hasStaticDefault;
    }

    public function getStaticDefault(): mixed
    {
        return $this->staticDefault;
    }

    /**
     * Allow this field to be written to when creating a new model.
     */
    public function writableOnCreate(): static
    {
        $this->writable = fn ($model, Context $context): bool => $context->creating();

        return $this;
    }

    /**
     * Allow this field to be written to when updating a model.
     */
    public function writableOnUpdate(): static
    {
        $this->writable = fn ($model, Context $context): bool => $context->updating();

        return $this;
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this->rule('nullable');
    }

    /**
     * Add hints for the generic admin tables and forms, merged with earlier ones.
     * `label` is a translation key or literal; the methods below set the other known
     * keys. Unknown keys are sent to the client too, and logged in debug mode.
     *
     * @param array<string, mixed> $hints
     */
    public function ui(array $hints): static
    {
        $this->ui = array_merge($this->ui, $hints);

        return $this;
    }

    /**
     * An int is the column's priority, higher first.
     */
    public function column(bool|int $column = true): static
    {
        return $this->ui(['column' => $column]);
    }

    public function columnHidden(bool|int $column = true): static
    {
        return $this->ui(['column' => $column, 'hidden' => true]);
    }

    /**
     * The form input to use; `hidden` keeps the field out of forms.
     */
    public function widget(string $widget): static
    {
        return $this->ui(['widget' => $widget]);
    }

    /**
     * @param string $placeholder translation key or literal
     */
    public function placeholder(string $placeholder): static
    {
        return $this->ui(['placeholder' => $placeholder]);
    }

    /**
     * @param string $help translation key or literal, shown under the form input
     */
    public function help(string $help): static
    {
        return $this->ui(['help' => $help]);
    }

    /**
     * @param string $group translation key or literal; fields of a group share a fieldset
     */
    public function group(string $group): static
    {
        return $this->ui(['group' => $group]);
    }

    /**
     * The field's position in the form, higher first.
     */
    public function priority(int $priority): static
    {
        return $this->ui(['priority' => $priority]);
    }

    /**
     * The attribute of a related record that labels it.
     */
    public function display(string $attribute): static
    {
        return $this->ui(['display' => $attribute]);
    }

    /**
     * Show the form input only when any of the conditions holds: a `required_*` rule, in any
     * spelling Laravel reads, with or without that prefix (`'if:type,developer'`,
     * `'without_all:a,b'`), or `['rule' => 'if', 'fields' => ['type'], 'values' => ['developer']]`
     * with the same rule names. A condition that can't be read is dropped, and logged in debug mode.
     *
     * @param string|array<mixed> $conditions
     */
    public function visibleWhen(string|array $conditions): static
    {
        return $this->ui(['visibleWhen' => $conditions]);
    }

    /**
     * Mark the field required in forms without checking it there, for a requirement that
     * only the server can judge.
     */
    public function markRequired(bool $markRequired = true): static
    {
        return $this->ui(['markRequired' => $markRequired]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUi(): array
    {
        return $this->ui;
    }
}
