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
use Illuminate\Support\Arr as ArrHelper;
use Illuminate\Support\Str as StrHelper;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use stdClass;
use Stringable;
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
 * Describes a single field, as far as the given actor may read or write it.
 *
 * What the client can't judge as the server does is left out. `requiredConditional`
 * means that only the server knows whether the field may be missing or empty.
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

    /** Kinds whose value is an object or an array on the server, so a form can't compare it with a condition's value. */
    protected const array SERVER_COMPARED_KINDS = ['date', 'datetime', 'array'];

    /**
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
     * @param list<'create'|'update'> $writeModes the modes to describe; `create` only if the actor can create
     *
     * @return FieldDescription|null
     */
    public function describe(Field $field, AbstractDatabaseResource $resource, array $contexts, array $sortable, array $writeModes = ['create', 'update']): ?array
    {
        try {
            return $this->describeField($field, $resource, $contexts, $sortable, $writeModes, ! $this->changesBeforeValidation($field, $resource));
        } catch (Throwable $e) {
            // Describe the field without its rules, so the server decides what it requires and accepts.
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
     *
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
            // A check that threw doesn't show that the actor may write the field, so the default is not published.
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

                    // Only a value that is sent needs checking, as create fills in the default of a missing one.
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
     * @param array<string, mixed> $ui
     *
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
            $given = $ui['visibleWhen'];
            $conditions = static::conditions($given);
            $given = is_array($given) && isset($given['rule']) ? [$given] : ArrHelper::wrap($given);

            if ($this->config->inDebugMode() && $unreadable = array_filter($given, fn (mixed $condition) => ! static::conditions([$condition]))) {
                $this->logger->warning(sprintf(
                    'Unreadable visibleWhen condition(s) %s on field [%s] of resource [%s].',
                    json_encode(array_values($unreadable), JSON_PARTIAL_OUTPUT_ON_ERROR),
                    $field->name,
                    $type
                ));
            }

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
     * Normalizes the conditions given to `visibleWhen()`. Those that can't be read
     * or that name an empty field are dropped.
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
            $rule = is_array($condition) ? ($condition['rule'] ?? null) : $condition;

            if (! is_string($rule)) {
                continue;
            }

            $rule = str_starts_with(RuleHints::ruleNames([$rule])[0] ?? '', 'required_') ? $rule : 'required_'.$rule;

            if (is_string($condition)) {
                array_push($conditions, ...RuleHints::requirements([$rule])['when']);
            } elseif (is_array($condition['fields'] ?? null) && ($name = RuleHints::conditionName($rule)) !== null) {
                $fields = array_filter($condition['fields'], 'is_string');

                if (count($fields) !== count($condition['fields'])) {
                    continue;
                }

                $entry = ['rule' => $name, 'fields' => array_values(array_map(RuleHints::fieldName(...), $fields))];

                if (isset($condition['values']) && is_array($condition['values'])) {
                    $values = array_map(fn (mixed $listed) => $listed instanceof BackedEnum ? $listed->value : $listed, $condition['values']);

                    if (array_filter($values, fn (mixed $listed) => $listed !== null && ! is_scalar($listed) && ! $listed instanceof Stringable)) {
                        continue;
                    }

                    $entry['values'] = array_values(array_map(fn ($listed) => is_bool($listed) ? var_export($listed, true) : ($listed === null ? null : (string) $listed), $values));
                }

                if ($entry['fields'] && (! empty($entry['values']) || ! in_array($name, RuleHints::VALUES_CONDITIONS, true))) {
                    $conditions[] = $entry;
                }
            }
        }

        return array_values(array_filter($conditions, fn (array $condition) => ! in_array('', $condition['fields'], true)));
    }

    /**
     * The type's own enum values are only included for actors who can see the field.
     *
     * @param array<string, mixed> $description
     *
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
     * `{prefix}_enum.{value}` is for when `{prefix}` itself is a label. The client
     * shows a value without a translation as it is.
     *
     * @param list<string> $values
     *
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
     * @return array{bool, bool} [writable, conditional]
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
     * The rules that apply in this context, or null when they can't be evaluated. A rule that
     * a closure built loses its parameters, which may hold data the actor cannot see.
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

        // Read only once, as a rule object may give another text on the next cast.
        return array_merge(...array_map(fn (array $entry) => RuleHints::read($entry['rule'], $entry['computed']), $evaluated));
    }

    /**
     * Whether the client can judge a condition on the field that `$reference` names. The
     * server finds it by its bare name when it is of the same type (attribute or
     * relationship) as `$field`, else with a prefix. An unknown name is absent on both sides.
     * With `$byValue`, the client must also be able to compare the field's value.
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
     * @param array<string, list<mixed>|null> $rules evaluated rules by write mode
     * @param array<string, DescribeContext> $contexts
     * @param array<string, true> $requiredModes write modes in which the field is (conditionally) required
     *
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
            // Replaces `constraints` as a whole on update. An empty array would become a JSON list.
            $description['constraintsOnUpdate'] = $byMode['update'] ?: new stdClass;
        }

        return $description;
    }

    /**
     * @param list<mixed> $rules one mode's rules
     *
     * @return array<string, mixed>
     */
    protected function constraints(array $rules, string $kind): array
    {
        // Requirements and nullability have their own descriptor keys.
        return array_diff_key(RuleHints::parse($rules, $kind), ['required' => true, 'nullable' => true]);
    }

    /**
     * The field's `validationMessages()` for the rules that apply, keyed by the constraint each rule produced.
     *
     * @param list<mixed> $rules
     * @param array<string, mixed> $constraints
     *
     * @return array<string, string>
     */
    protected function messages(Field $field, Context $context, array $rules, array $constraints, bool $required, string $label): array
    {
        if (! method_exists($field, 'getValidationMessages')) {
            return [];
        }

        $custom = $field->getValidationMessages($context->withField($field));
        // The first message for a constraint wins, and `required` may also produce `filled`, so an own `filled` message goes first.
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

                // Drop a message with a placeholder left over; the client shows its generic one.
                if (! preg_match('/(?<![\w:]):[A-Za-z][A-Za-z_]*/', $text)) {
                    $messages[$constraint] = $text;
                }
            }
        }

        return $messages;
    }

    /**
     * @param list<string> $parameters
     * @param callable(string): string $other the display name of another field
     *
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
     * Whether create gives a missing field a default that satisfies `required`; null when a closure computes it.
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
     * A closure default is left out, as it may read data the actor cannot see.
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
