<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Describe;

use BackedEnum;
use Flarum\Api\Context;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema\Type\Arr as FlarumArr;
use Flarum\Foundation\Config;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Support\Str as StrHelper;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use stdClass;
use Symfony\Component\Translation\TranslatorBagInterface;
use Throwable;
use Tobyz\JsonApiServer\Schema\Field\Attribute;
use Tobyz\JsonApiServer\Schema\Field\Field;
use Tobyz\JsonApiServer\Schema\Field\Relationship;
use Tobyz\JsonApiServer\Schema\Field\ToMany;
use Tobyz\JsonApiServer\Schema\Type\Arr;
use Tobyz\JsonApiServer\Schema\Type\Boolean;
use Tobyz\JsonApiServer\Schema\Type\Date;
use Tobyz\JsonApiServer\Schema\Type\DateTime;
use Tobyz\JsonApiServer\Schema\Type\Integer;
use Tobyz\JsonApiServer\Schema\Type\Number;
use Tobyz\JsonApiServer\Schema\Type\Str;

/**
 * Describes a single field against synthetic contexts.
 *
 * Visibility fails closed: a field is visible only when a read mode says so, and
 * a check that throws counts as "not visible". Writability fails open and is
 * flagged `conditional`. Requirements are described per write mode: `required`
 * when unconditional, `requiredWhen` for Laravel's conditional required rules,
 * and `requiredConditional` when a required-type rule cannot be described, or a
 * `Rule::when()` may require the field or make it nullable, so the server
 * decides. Create fills in the default of a missing field before validating: a
 * non-empty static default lifts the requirement, a closure default leaves it to
 * the server, and so does a `Rule::when()` next to either. Constraints come from
 * the same evaluated rules: `constraints` for create (or update, when the field
 * cannot be created), and `constraintsOnUpdate` when update's differ. A field
 * whose value the server changes before validating it has neither, and no
 * condition on it is described: the server decides.
 *
 * @internal Not part of the extension API; use the extenders.
 *
 * @phpstan-type Condition array{rule: string, fields: list<string>, values?: list<string|null>}
 * @phpstan-type Constraints array{
 *     filled?: true, present?: true, accepted?: true, declined?: true, format?: string,
 *     minLength?: int, maxLength?: int, minimum?: int|float, maximum?: int|float,
 *     exclusiveMinimum?: int|float, exclusiveMaximum?: int|float, multipleOf?: int|float,
 *     integer?: true, minItems?: int, maxItems?: int, items?: array{enum: list<string>},
 *     enum?: list<string>,
 *     pattern?: string, patternFlags?: string, patterns?: list<array{pattern: string, flags?: string}>,
 *     messages?: array<string, string>
 * }
 * @phpstan-type UiHints array{
 *     column?: bool|int, display?: string, placeholder?: string, widget?: string, help?: string,
 *     hidden?: bool, group?: string, priority?: int, visibleWhen?: list<Condition>,
 *     markRequired?: bool,
 *     ...<string, mixed>
 * }
 * @phpstan-type FieldDescription array{
 *     name: string,
 *     kind: 'string'|'boolean'|'integer'|'number'|'datetime'|'date'|'array'|'toOne'|'toMany',
 *     label: string,
 *     visible?: false,
 *     required?: array{create?: true, update?: true},
 *     requiredWhen?: array{create?: list<Condition>, update?: list<Condition>},
 *     requiredConditional?: true,
 *     writable?: array{create?: true, update?: true},
 *     nullable?: true,
 *     conditional?: true,
 *     relationship?: array{types: list<string>},
 *     constraints?: Constraints,
 *     constraintsOnUpdate?: Constraints|stdClass,
 *     enumLabels?: array<string, string>,
 *     default?: scalar,
 *     sortable?: true,
 *     ui?: UiHints
 * }
 */
class FieldDescriber
{
    /** Known `ui` hints; others are logged in debug mode as a likely typo. */
    public const array UI_KEYS = [
        'column', 'display', 'label', 'placeholder', 'widget', 'help', 'hidden',
        'group', 'priority', 'visibleWhen', 'markRequired',
    ];

    /** Types whose `deserialize()` leaves the value as the form sends it, or only parses a date. */
    protected const array STOCK_TYPES = [
        Arr::class, Boolean::class, Date::class, DateTime::class, FlarumArr::class, Number::class, Str::class,
    ];

    /** Kinds that the server compares as an object or an array with a condition's listed value, which the form can't judge. */
    protected const array SERVER_COMPARED_KINDS = ['date', 'datetime', 'array'];

    /**
     * Lookups are memoised: a descriptor asks for the same keys once per field and mode.
     *
     * @var array<string, string|null>
     */
    protected array $translations = [];

    public function __construct(
        protected TranslatorInterface $translator,
        protected Config $config,
        protected LoggerInterface $logger
    ) {
    }

    /**
     * @param array{create: DescribeContext, update: DescribeContext, show: DescribeContext, index: DescribeContext} $contexts
     * @param array<string, true> $sortable names of sorts visible to the actor
     * @param list<'create'|'update'> $writeModes the write modes the actor has at type level;
     *                                           create is dropped when the actor cannot create
     * @return FieldDescription|null
     */
    public function describe(Field $field, AbstractDatabaseResource $resource, array $contexts, array $sortable, array $writeModes = ['create', 'update']): ?array
    {
        try {
            return $this->describeField($field, $resource, $contexts, $sortable, $writeModes, ! $this->changesBeforeValidation($field, $resource));
        } catch (Throwable $e) {
            // Fail closed on rules that cannot be inspected: the field is still
            // described, but the server decides what it requires and accepts.
            $this->report($e, $field, $resource->type());

            return $this->describeField($field, $resource, $contexts, $sortable, $writeModes, false);
        }
    }

    /**
     * Whether the rules may see another value than the one the client sent.
     *
     * @see \Flarum\Api\Endpoint\Create::setUp()
     */
    public function changesBeforeValidation(Field $field, AbstractDatabaseResource $resource): bool
    {
        return $field->deserializer !== null
            || ($field instanceof Attribute && $field->type && ! in_array((new ReflectionMethod($field->type, 'deserialize'))->class, self::STOCK_TYPES, true))
            || (new ReflectionMethod($resource, 'mutateDataBeforeValidation'))->class !== AbstractDatabaseResource::class;
    }

    /**
     * @param array{create: DescribeContext, update: DescribeContext, show: DescribeContext, index: DescribeContext} $contexts
     * @param array<string, true> $sortable
     * @param list<'create'|'update'> $writeModes
     * @return FieldDescription|null
     */
    protected function describeField(Field $field, AbstractDatabaseResource $resource, array $contexts, array $sortable, array $writeModes, bool $inspectRules): ?array
    {
        $visible = $this->visible($field, $contexts);

        $conditional = false;
        $publishDefault = false;
        $writable = [];
        $required = [];
        $requiredWhen = [];
        $requiredConditional = false;
        $rules = [];

        foreach ($writeModes as $mode) {
            [$isWritable, $failed] = $this->writable($field, $contexts[$mode]);

            $conditional = $conditional || $failed;
            // A default only fills a create form, and a check that failed only guesses that there is one.
            $publishDefault = $publishDefault || ($mode === 'create' && $isWritable && ! $failed);

            if ($isWritable) {
                $writable[$mode] = true;
                $rules[$mode] = $inspectRules ? $this->rules($field, $contexts[$mode]) : null;

                $requirements = $rules[$mode] === null
                    ? ['always' => false, 'when' => [], 'undescribable' => true]
                    : RuleHints::requirements($rules[$mode], fn (string $reference, bool $byValue) => $this->resolves($reference, $byValue, $field, $resource));

                if ($mode === 'create' && $rules[$mode] !== null && ($filledIn = $this->createFillsIn($field)) !== false) {
                    $requirements = [
                        'always' => false,
                        'when' => [],
                        'undescribable' => ($filledIn === null && array_filter($requirements) !== []) || RuleHints::hasConditionalRules($rules[$mode]),
                    ];

                    // The client only needs to check a value it sends, as next to `sometimes`.
                    $rules[$mode][] = 'sometimes';
                }

                if ($requirements['always']) {
                    $required[$mode] = true;
                }

                if ($requirements['when']) {
                    $requiredWhen[$mode] = $requirements['when'];
                }

                $requiredConditional = $requiredConditional || $requirements['undescribable'];
            }
        }

        if (! $visible && ! $writable) {
            return null;
        }

        $kind = $this->kind($field);
        $ui = method_exists($field, 'getUi') ? $field->getUi() : [];

        $description = [
            'name' => $field->name,
            'kind' => $kind,
            'label' => $this->label($field, $resource->type(), $ui['label'] ?? null),
        ];

        if (! $visible) {
            $description['visible'] = false;
        }

        if ($required) {
            $description['required'] = $required;
        }

        if ($requiredWhen) {
            $description['requiredWhen'] = $requiredWhen;
        }

        if ($requiredConditional) {
            $description['requiredConditional'] = true;
        }

        if ($writable) {
            $description['writable'] = $writable;
        }

        if ($field->nullable || $this->hasRule($rules, 'nullable')) {
            $description['nullable'] = true;
        }

        if ($conditional) {
            $description['conditional'] = true;
        }

        if ($field instanceof Relationship) {
            // `$collections` is a typed property that a custom relationship may never set.
            $description['relationship'] = ['types' => isset($field->collections) ? array_values($field->collections) : []];
        } else {
            $requiredModes = array_fill_keys(array_keys($required + $requiredWhen), true);

            $description += $this->constraintsByMode($field, $kind, $rules, $contexts, $requiredModes, $description['label']);

            if ($enumLabels = $this->enumLabels($resource->type(), $field->name, $this->enumValues($field, $description))) {
                $description['enumLabels'] = $enumLabels;
            }

            $default = $publishDefault ? $this->defaultValue($field, $kind) : null;

            if ($default !== null) {
                $description['default'] = $default;
            }
        }

        if (isset($sortable[$field->name])) {
            $description['sortable'] = true;
        }

        $ui = $this->ui($ui, $field, $resource->type());

        if ($ui) {
            $description['ui'] = $ui;
        }

        return $description;
    }

    public function report(Throwable $e, Field $field, string $type): void
    {
        if ($this->config->inDebugMode()) {
            $this->logger->warning(sprintf(
                'Could not fully describe field [%s] of resource [%s]: %s',
                $field->name,
                $type,
                $e->getMessage()
            ), ['exception' => $e]);
        }
    }

    /**
     * Prepares the `ui` hints for the client: the label is resolved separately,
     * `placeholder`, `help` and `group` are translated when they are existing
     * translation keys, and `visibleWhen` is normalized to a list of conditions.
     *
     * @param array<string, mixed> $ui
     * @return array<string, mixed>
     */
    protected function ui(array $ui, Field $field, string $type): array
    {
        unset($ui['label']);

        foreach (['placeholder', 'help', 'group'] as $key) {
            if (isset($ui[$key]) && is_string($ui[$key])) {
                $ui[$key] = $this->translate($ui[$key]) ?? $ui[$key];
            }
        }

        if (array_key_exists('visibleWhen', $ui)) {
            $conditions = static::conditions($ui['visibleWhen']);

            if ($conditions) {
                $ui['visibleWhen'] = $conditions;
            } else {
                unset($ui['visibleWhen']);
            }
        }

        if ($this->config->inDebugMode() && $unknown = array_diff(array_keys($ui), self::UI_KEYS)) {
            $this->logger->warning(sprintf(
                'Unknown ui hint(s) [%s] on field [%s] of resource [%s].',
                implode(', ', $unknown),
                $field->name,
                $type
            ));
        }

        return $ui;
    }

    /**
     * Normalizes `visibleWhen`: a condition (`['rule' => 'if', 'fields' => [...], 'values' => [...]]`),
     * a list of them, or Laravel-style shorthands (`'if:type,developer'`, `'with:email'`,
     * `'required_without:token'`). Conditions that cannot be read are dropped.
     *
     * @return list<array{rule: string, fields: list<string>, values?: list<string|null>}>
     */
    public static function conditions(mixed $value): array
    {
        if (is_string($value) || (is_array($value) && isset($value['rule']))) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $conditions = [];

        foreach ($value as $condition) {
            if (is_string($condition)) {
                $rule = str_starts_with($condition, 'required_') ? $condition : 'required_'.StrHelper::snake($condition);
                array_push($conditions, ...RuleHints::requirements([$rule])['when']);
            } elseif (is_array($condition) && is_string($condition['rule'] ?? null) && is_array($condition['fields'] ?? null)) {
                $entry = ['rule' => $condition['rule'], 'fields' => array_values(array_map('strval', $condition['fields']))];

                if (isset($condition['values']) && is_array($condition['values'])) {
                    $entry['values'] = array_values(array_map(fn ($listed) => is_bool($listed) ? var_export($listed, true) : ($listed === null ? null : (string) $listed), $condition['values']));
                }

                $conditions[] = $entry;
            }
        }

        return $conditions;
    }

    /**
     * The enum values to label: those the field accepts in any write mode, and those its
     * type lists when the actor can see the field. The server does not enforce the latter.
     *
     * @param array<string, mixed> $description
     * @return list<string>
     */
    protected function enumValues(Field $field, array $description): array
    {
        $schemas = [(array) ($description['constraints'] ?? []), (array) ($description['constraintsOnUpdate'] ?? [])];

        if ($field instanceof Attribute && $field->type && ($description['visible'] ?? true)) {
            $schemas[] = $field->type->schema();
        }

        $values = [];

        foreach ($schemas as $schema) {
            array_push($values, ...($schema['enum'] ?? []), ...($schema['items']['enum'] ?? []));
        }

        $values = array_map(fn (mixed $value) => $value instanceof BackedEnum ? $value->value : $value, $values);

        // A type may list anything, such as the cases of a pure enum.
        return array_values(array_unique(array_map('strval', array_filter($values, 'is_scalar'))));
    }

    /**
     * Translated labels of enum values, by convention: `{prefix}.{value}`, then
     * `{prefix}_enum.{value}` (for when `{prefix}` itself is a label), where the
     * prefix is `core.admin.resource.{type}.{snake_name}`. Values without a
     * translation are left out: the client shows the raw value.
     *
     * @param list<string> $values
     * @return array<string, string>
     */
    public function enumLabels(string $type, string $name, array $values, string $infix = ''): array
    {
        $prefix = "core.admin.resource.$type.$infix".StrHelper::snake($name);
        $labels = [];

        foreach ($values as $value) {
            $label = $this->translate("$prefix.$value") ?? $this->translate("{$prefix}_enum.$value");

            if ($label !== null) {
                $labels[$value] = $label;
            }
        }

        return $labels;
    }

    /**
     * A field is visible when it would be serialized on at least one read endpoint.
     *
     * @param array<string, DescribeContext> $contexts
     */
    protected function visible(Field $field, array $contexts): bool
    {
        foreach (['show', 'index'] as $mode) {
            try {
                if ($field->isVisible($contexts[$mode]->withField($field))) {
                    return true;
                }
            } catch (Throwable) {
                // Fail closed.
            }
        }

        return false;
    }

    /**
     * @return array{bool, bool} [writable, conditional]; a check that throws fails open, flagged conditional
     */
    protected function writable(Field $field, Context $context): array
    {
        try {
            return [$field->isWritable($context->withField($field)), false];
        } catch (Throwable) {
            return [true, true];
        }
    }

    /**
     * The field's rules evaluated for one write mode, so conditional rules only
     * count where they apply, and without the parameters of those a closure built,
     * which may hold data the actor cannot see. Null when they cannot be evaluated:
     * the server decides.
     *
     * @return list<mixed>|null
     */
    protected function rules(Field $field, Context $context): ?array
    {
        if (! method_exists($field, 'getEvaluatedRules')) {
            return [];
        }

        try {
            $evaluated = $field->getEvaluatedRules($context->withField($field));
        } catch (Throwable) {
            return null;
        }

        // Read once: a rule object may give another text on the next cast.
        return array_merge(...array_map(fn (array $entry) => RuleHints::read($entry['rule'], $entry['computed']), $evaluated));
    }

    /**
     * Whether the server finds the field that a condition on `$field` names: by its bare
     * name when both are attributes or both relationships, else with a prefix. A name of
     * no field is absent on the client as well. A condition on a value (`$byValue`) also
     * needs one that the server compares as the client does.
     *
     * @see \Flarum\Api\Endpoint\Concerns\SavesAndValidatesData::assertDataValid()
     */
    protected function resolves(string $reference, bool $byValue, Field $field, AbstractDatabaseResource $resource): bool
    {
        $prefix = $field instanceof Relationship ? 'attributes.' : 'relationships.';
        $isPrefixed = str_starts_with($reference, $prefix);
        $name = $isPrefixed ? substr($reference, strlen($prefix)) : $reference;

        if (str_contains($name, '.')) {
            return false;
        }

        foreach ($resource->resolveFields() as $other) {
            if ($other->name === $name) {
                return $isPrefixed === (($other instanceof Relationship) !== ($field instanceof Relationship))
                    && ! ($byValue && in_array($this->kind($other), self::SERVER_COMPARED_KINDS, true));
            }
        }

        return true;
    }

    /**
     * @param array<string, list<mixed>|null> $rules evaluated rules by write mode
     */
    protected function hasRule(array $rules, string $name): bool
    {
        foreach ($rules as $modeRules) {
            if (in_array($name, RuleHints::ruleNames($modeRules ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    protected function kind(Field $field): string
    {
        if ($field instanceof Relationship) {
            return $field instanceof ToMany ? 'toMany' : 'toOne';
        }

        $type = $field instanceof Attribute ? $field->type : null;

        return match (true) {
            $type instanceof Boolean => 'boolean',
            $type instanceof Integer => 'integer',
            $type instanceof Number => 'number',
            $type instanceof DateTime => 'datetime',
            $type instanceof Date => 'date',
            $type instanceof Arr, $type instanceof FlarumArr => 'array',
            default => 'string',
        };
    }

    /**
     * Resolves the label:
     * 1. `ui.label`, translated when it is an existing key, otherwise literal;
     * 2. `core.admin.resource.{type}.{snake_name}`, when it exists;
     * 3. the humanised field name (`joinTime` becomes "Join time").
     */
    protected function label(Field $field, string $type, mixed $uiLabel): string
    {
        if (is_string($uiLabel) && $uiLabel !== '') {
            return $this->translate($uiLabel) ?? $uiLabel;
        }

        $snake = StrHelper::snake($field->name);

        return $this->translate("core.admin.resource.$type.$snake")
            ?? ucfirst(str_replace('_', ' ', $snake));
    }

    public function translate(string $key): ?string
    {
        // Only key-shaped strings: a literal label must not reach the message formatter.
        if (! preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/i', $key)) {
            return null;
        }

        if (array_key_exists($key, $this->translations)) {
            return $this->translations[$key];
        }

        $exists = $this->translator instanceof TranslatorBagInterface
            ? $this->translator->getCatalogue()->has($key)
            : $this->translator->trans($key) !== $key;

        return $this->translations[$key] = $exists ? $this->translator->trans($key) : null;
    }

    /**
     * The `constraints` and `constraintsOnUpdate` keys, for the modes in which the
     * actor can write the field.
     *
     * Each mode's constraints carry `messages`: the field's custom validation
     * messages for that mode, keyed by the constraint they explain.
     *
     * @param array<string, list<mixed>|null> $rules evaluated rules by write mode
     * @param array<string, DescribeContext> $contexts
     * @param array<string, true> $requiredModes write modes in which the field is (conditionally) required
     * @return array{constraints?: array<string, mixed>, constraintsOnUpdate?: array<string, mixed>|stdClass}
     */
    protected function constraintsByMode(Field $field, string $kind, array $rules, array $contexts, array $requiredModes, string $label): array
    {
        if (! $rules) {
            return [];
        }

        $byMode = [];

        foreach ($rules as $mode => $modeRules) {
            $constraints = $this->constraints($modeRules ?? [], $kind);

            if ($messages = $this->messages($field, $contexts[$mode], $modeRules ?? [], $constraints, isset($requiredModes[$mode]), $label)) {
                $constraints['messages'] = $messages;
            }

            $byMode[$mode] = $constraints;
        }
        $primary = $byMode['create'] ?? $byMode['update'];

        $description = $primary ? ['constraints' => $primary] : [];

        if (isset($byMode['create'], $byMode['update']) && $byMode['update'] != $byMode['create']) {
            // A full replacement, so a client can swap sets by mode. An empty array would become a JSON list.
            $description['constraintsOnUpdate'] = $byMode['update'] ?: new stdClass;
        }

        return $description;
    }

    /**
     * @param list<mixed> $rules one mode's rules
     * @return array<string, mixed>
     */
    protected function constraints(array $rules, string $kind): array
    {
        // Requirements and nullability have their own descriptor keys.
        return array_diff_key(RuleHints::parse($rules, $kind), ['required' => true, 'nullable' => true]);
    }

    /**
     * The field's custom validation messages (`validationMessages()`) for the
     * rules that apply in one mode, keyed by the constraint each rule produced.
     * Message keys may be `{field}.{rule}` or a bare `{rule}`, as in Laravel.
     * Laravel's placeholders are filled in where the rule or constraints give
     * them; a message left with an unresolved placeholder is dropped.
     *
     * @param list<mixed> $rules
     * @param array<string, mixed> $constraints
     * @return array<string, string>
     */
    protected function messages(Field $field, Context $context, array $rules, array $constraints, bool $required, string $label): array
    {
        if (! method_exists($field, 'getValidationMessages')) {
            return [];
        }

        $custom = $field->getValidationMessages($context->withField($field));
        // The first message for a constraint is kept: an own `filled` message goes before the one of `required`.
        $custom = array_intersect_key($custom, ['filled' => true, $field->name.'.filled' => true]) + $custom;
        $attributes = method_exists($field, 'getValidationAttributes') ? $field->getValidationAttributes($context->withField($field)) : [];

        $attribute = is_string($attributes[$field->name] ?? null) ? $attributes[$field->name] : StrHelper::lower($label);
        $min = $constraints['minLength'] ?? $constraints['minimum'] ?? $constraints['minItems'] ?? null;
        $max = $constraints['maxLength'] ?? $constraints['maximum'] ?? $constraints['maxItems'] ?? null;

        $common = [
            ':attribute' => $attribute,
            ':Attribute' => ucfirst($attribute),
            ':ATTRIBUTE' => StrHelper::upper($attribute),
            ':min' => $min === null ? null : (string) $min,
            ':max' => $max === null ? null : (string) $max,
            ':size' => $min !== null && $min === $max ? (string) $min : null,
        ];

        $parameters = RuleHints::ruleParameters($rules);
        $other = fn (string $name) => is_string($attributes[$name = RuleHints::fieldName($name)] ?? null)
            ? $attributes[$name]
            : str_replace('_', ' ', StrHelper::snake($name));
        $names = RuleHints::ruleNames($rules);
        $messages = [];

        foreach ($custom as $key => $message) {
            if (! is_string($key) || ! is_string($message)) {
                continue;
            }

            if (str_starts_with($key, $field->name.'.')) {
                $rule = substr($key, strlen($field->name) + 1);
            } elseif (! str_contains($key, '.')) {
                $rule = $key;
            } else {
                continue;
            }

            if (! in_array($rule, $names, true)) {
                continue;
            }

            foreach (RuleHints::constraintKeys($rule) as $constraint) {
                $present = match ($constraint) {
                    'required' => $required,
                    'pattern' => isset($constraints['pattern']) || isset($constraints['patterns']),
                    default => isset($constraints[$constraint]),
                };

                if (! $present || isset($messages[$constraint])) {
                    continue;
                }

                $text = strtr($this->translate($message) ?? $message, array_filter(
                    $this->rulePlaceholders($rule, $parameters[$rule] ?? [], $other) + $common,
                    fn ($value) => $value !== null
                ));

                // An unresolved placeholder would show raw: the client's generic message is better.
                if (! preg_match('/(?<![\w:]):[A-Za-z][A-Za-z_]*/', $text)) {
                    $messages[$constraint] = $text;
                }
            }
        }

        return $messages;
    }

    /**
     * Laravel's placeholders for one rule, from its own parameters.
     *
     * @param list<string> $parameters
     * @param callable(string): string $other the display name of another field
     * @return array<string, string|null>
     */
    protected function rulePlaceholders(string $rule, array $parameters, callable $other): array
    {
        $first = $parameters[0] ?? null;

        return match ($rule) {
            'min' => [':min' => $first],
            'max' => [':max' => $first],
            'size' => [':size' => $first],
            'digits' => [':digits' => $first],
            'between', 'digits_between' => [':min' => $first, ':max' => $parameters[1] ?? null],
            'gt', 'lt', 'gte', 'lte', 'multiple_of' => [':value' => is_numeric($first) ? $first : null],
            'in' => [':values' => $parameters ? implode(', ', $parameters) : null],
            'required_if', 'required_unless' => [
                ':other' => $first === null ? null : $other($first),
                ':value' => $parameters[1] ?? null,
                ':values' => count($parameters) > 1 ? implode(', ', array_slice($parameters, 1)) : null,
            ],
            'required_with', 'required_with_all', 'required_without', 'required_without_all' => [
                ':values' => $parameters ? implode(' / ', array_map($other, $parameters)) : null,
            ],
            'required_if_accepted', 'required_if_declined' => [':other' => $first === null ? null : $other($first)],
            default => [],
        };
    }

    /**
     * Whether create gives a missing field a value that satisfies `required`; null
     * when a closure computes the default, so only the server knows.
     */
    public function createFillsIn(Field $field): ?bool
    {
        if (! $field->default) {
            return false;
        }

        if (! method_exists($field, 'hasStaticDefault') || ! method_exists($field, 'getStaticDefault') || ! $field->hasStaticDefault()) {
            return null;
        }

        $default = $field->getStaticDefault();

        // A relationship's default is its JSON:API form, `['data' => ...]`.
        return filled($field instanceof Relationship ? data_get($default, 'data') : $default);
    }

    /**
     * Only a static default (`->default('x')`) is published. A closure default is computed
     * server-side and may read data the actor cannot see, so it is never evaluated here.
     */
    protected function defaultValue(Field $field, string $kind): mixed
    {
        if (! in_array($kind, ['string', 'boolean', 'integer', 'number'], true)
            || ! method_exists($field, 'hasStaticDefault') || ! method_exists($field, 'getStaticDefault')
            || ! $field->hasStaticDefault()) {
            return null;
        }

        $value = $field->getStaticDefault();

        return is_scalar($value) ? $value : null;
    }
}
