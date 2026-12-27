<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Describe;

use BackedEnum;
use Illuminate\Contracts\Validation\ImplicitRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rules\ArrayRule;
use Illuminate\Validation\Rules\Date;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\Numeric;
use Illuminate\Validation\Rules\ProhibitedIf;
use Illuminate\Validation\Rules\ProhibitedUnless;
use Illuminate\Validation\Rules\RequiredIf;
use Illuminate\Validation\Rules\RequiredUnless;
use Illuminate\Validation\Rules\StringRule;
use Stringable;
use Throwable;

/**
 * Parses Laravel validation rules into the constraints a client can check.
 *
 * @internal Not part of the extension API; use the extenders.
 */
class RuleHints
{
    /** PCRE modifiers that mean the same as the JS `RegExp` flag of that letter. */
    protected const array JS_FLAGS = ['i', 'm', 's', 'u'];

    protected const array BRACKETS = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'];

    /** What `\s` matches in PCRE without `u`; JS's `\s` matches more. */
    protected const string ASCII_WHITESPACE = ' \t-\r';

    /**
     * With `i`, JS also reads U+017F as `s` and U+212A as `k`. That can make it refuse a value at `\b`
     * and at a negative lookaround for more than digits and hyphens.
     */
    protected const string FOLDED = '/\\\\b|\(\?<?!(?!(?:(?:\[[0-9-]+\]|[0-9-])[*+?]?)*\$?\))/';

    protected const array FORMATS = [
        'email' => 'email',
        'url' => 'uri',
        'uuid' => 'uuid',
        'ulid' => 'ulid',
        'ip' => 'ip',
        'ipv4' => 'ipv4',
        'ipv6' => 'ipv6',
        'hex_color' => 'hex-color',
    ];

    /** Rules next to which Laravel applies `min`, `max`, `size` and `between` to the value, not its length. */
    protected const array NUMERIC_RULES = ['numeric', 'integer', 'decimal'];

    protected const array REQUIRED_CONDITIONS = [
        'required_with' => 'with',
        'required_with_all' => 'withAll',
        'required_without' => 'without',
        'required_without_all' => 'withoutAll',
        'required_if' => 'if',
        'required_unless' => 'unless',
        'required_if_accepted' => 'ifAccepted',
        'required_if_declined' => 'ifDeclined',
    ];

    /** Conditions whose remaining arguments are the values compared against. */
    public const array VALUES_CONDITIONS = ['if', 'unless'];

    /**
     * @param list<mixed> $rules
     *
     * @return array<string, mixed> the `Constraints` of {@see FieldDescriber}, `required` and `nullable`
     */
    public static function parse(array $rules, string $kind = 'string'): array
    {
        $rules = static::normalize($rules);

        if (array_filter($rules, static::leavesFieldToServer(...))) {
            return [];
        }

        $names = static::ruleNames($rules);

        $space = match (true) {
            $kind === 'array' => 'items',
            array_intersect(self::NUMERIC_RULES, $names) !== [] => 'value',
            $kind === 'string' => 'length',
            default => null,
        };

        $hints = [];
        $patterns = [];

        foreach (array_filter($rules, 'is_string') as $rule) {
            [$name, $parameters] = static::split($rule);
            $number = is_numeric($parameters[0] ?? null) ? 0 + $parameters[0] : null;

            switch ($name) {
                case 'required':
                case 'nullable':
                case 'filled':
                case 'present':
                case 'accepted':
                case 'declined':
                case 'integer':
                    $hints[$name] = true;
                    break;

                case 'multiple_of':
                    if ($number !== null) {
                        $hints['multipleOf'] = $number;
                    }
                    break;

                case 'min':
                case 'gte':
                case 'max':
                case 'lte':
                case 'gt':
                case 'lt':
                    if ($number !== null) {
                        static::bound($hints, $space, $name, $number);
                    }
                    break;

                case 'size':
                    if ($number !== null) {
                        static::bound($hints, $space, 'min', $number);
                        static::bound($hints, $space, 'max', $number);
                    }
                    break;

                case 'between':
                    if ($number !== null && count($parameters) === 2 && is_numeric($parameters[1])) {
                        static::bound($hints, $space, 'min', $number);
                        static::bound($hints, $space, 'max', 0 + $parameters[1]);
                    }
                    break;

                case 'digits':
                    if (ctype_digit($parameters[0] ?? '')) {
                        $patterns[] = ['pattern' => "^[0-9]{{$parameters[0]}}$"];
                    }
                    break;

                case 'digits_between':
                    if (count($parameters) === 2 && ctype_digit($parameters[0]) && ctype_digit($parameters[1])) {
                        $patterns[] = ['pattern' => "^[0-9]{{$parameters[0]},{$parameters[1]}}$"];
                    }
                    break;

                case 'in':
                    if ($parameters && $kind === 'array') {
                        // Laravel checks each item of an array value against the list.
                        $hints['items'] = ['enum' => $parameters];
                    } elseif ($parameters) {
                        $hints['enum'] = $parameters;
                    }
                    break;

                case 'regex':
                    if ($pattern = static::pattern($parameters[0] ?? '')) {
                        $patterns[] = $pattern;
                    }
                    break;

                default:
                    if (isset(self::FORMATS[$name])) {
                        $hints['format'] = self::FORMATS[$name];
                    }
            }
        }

        // `sometimes` only validates a present field, so `required` only forbids an empty value.
        if (isset($hints['required']) && in_array('sometimes', $names, true)) {
            unset($hints['required']);
            $hints['filled'] = true;
        }

        if (count($patterns) > 1) {
            $hints['patterns'] = $patterns;
        } elseif ($patterns) {
            $hints['pattern'] = $patterns[0]['pattern'];

            if (isset($patterns[0]['flags'])) {
                $hints['patternFlags'] = $patterns[0]['flags'];
            }
        }

        return $hints;
    }

    /**
     * How the rules require a field: `always`, or `when` any of the conditions holds.
     * `undescribable` means that only the server knows the rest.
     *
     * A `null` among the values matches a null field and, for `unless` only, an absent one.
     *
     * @param list<mixed> $rules
     * @param (callable(string, bool): bool)|null $resolves whether the client can judge a condition on the named field,
     *                                                      by its value (true) or its presence (false)
     *
     * @return array{always: bool, when: list<array{rule: string, fields: list<string>, values?: list<string|null>}>, undescribable: bool}
     */
    public static function requirements(array $rules, ?callable $resolves = null): array
    {
        $rules = static::normalize($rules);
        $names = static::ruleNames($rules);

        if (in_array('sometimes', $names, true)) {
            return ['always' => false, 'when' => [], 'undescribable' => static::hasConditionalRules($rules)];
        }

        $always = in_array('required', $names, true);
        $when = [];

        // Implicit rules run even when the field is missing, so they may require it.
        $undescribable = array_filter($rules, fn (mixed $rule) => $rule instanceof ConditionalRules
            || $rule instanceof RequiredIf || $rule instanceof RequiredUnless || $rule instanceof ImplicitRule
            || ($rule instanceof ValidationRule && ($rule->implicit ?? false) === true)) !== [];

        foreach (array_filter($rules, 'is_string') as $rule) {
            [$name, $parameters] = static::split($rule);

            if (! str_starts_with($name, 'required_') || $name === 'required_array_keys') {
                continue;
            }

            $condition = self::REQUIRED_CONDITIONS[$name] ?? null;
            $hasValues = in_array($condition, self::VALUES_CONDITIONS, true);

            if ($condition === null || count($parameters) < ($hasValues ? 2 : 1)) {
                $undescribable = true;

                continue;
            }

            $byValue = ! str_starts_with($condition, 'with');
            $references = $byValue ? [$parameters[0]] : $parameters;

            if ($resolves && array_filter($references, fn (string $reference) => $resolves($reference, $byValue)) !== $references) {
                $undescribable = true;

                continue;
            }

            $entry = ['rule' => $condition, 'fields' => array_map(static::fieldName(...), $references)];

            if ($hasValues) {
                $entry['values'] = array_map(fn (string $value) => $value === 'null' ? null : $value, array_slice($parameters, 1));
            }

            $when[] = $entry;
        }

        if (($always || $when) && array_filter($rules, static::leavesFieldToServer(...))) {
            return ['always' => false, 'when' => [], 'undescribable' => true];
        }

        return ['always' => $always, 'when' => $always ? [] : $when, 'undescribable' => $undescribable];
    }

    public static function conditionName(string $rule): ?string
    {
        [$name, $parameters] = static::split($rule);

        return $parameters ? null : (self::REQUIRED_CONDITIONS[$name] ?? null);
    }

    /**
     * @param list<mixed> $rules
     */
    public static function hasConditionalRules(array $rules): bool
    {
        return array_filter($rules, fn (mixed $rule) => $rule instanceof ConditionalRules) !== [];
    }

    /**
     * @param list<mixed> $rules
     *
     * @return list<string>
     */
    public static function ruleNames(array $rules): array
    {
        return array_values(array_map(
            fn (string $rule) => static::split($rule)[0],
            array_filter(static::normalize($rules), 'is_string')
        ));
    }

    /**
     * @param list<mixed> $rules
     *
     * @return array<string, list<string>>
     */
    public static function ruleParameters(array $rules): array
    {
        $parameters = [];

        foreach (array_filter(static::normalize($rules), 'is_string') as $rule) {
            [$name, $arguments] = static::split($rule);

            if ($arguments) {
                $parameters[$name] ??= $arguments;
            }
        }

        return $parameters;
    }

    /**
     * The descriptor keys that a rule's custom message may belong to, whatever the field's kind.
     *
     * @return list<string>
     */
    public static function constraintKeys(string $rule): array
    {
        if (str_starts_with($rule, 'required_') && $rule !== 'required_array_keys') {
            return ['required'];
        }

        $lower = ['minLength', 'minimum', 'minItems'];
        $upper = ['maxLength', 'maximum', 'maxItems'];

        return match ($rule) {
            'required' => ['required', 'filled'],
            'regex', 'digits', 'digits_between' => ['pattern'],
            'min' => $lower,
            'max' => $upper,
            'gte' => ['minimum'],
            'lte' => ['maximum'],
            'gt' => ['exclusiveMinimum'],
            'lt' => ['exclusiveMaximum'],
            'size', 'between' => [...$lower, ...$upper],
            'in', 'enum' => ['enum', 'items'],
            'multiple_of' => ['multipleOf'],
            'accepted', 'declined', 'filled', 'integer' => [$rule],
            default => isset(self::FORMATS[$rule]) ? ['format'] : [],
        };
    }

    /**
     * Rewrites a PCRE pattern for a JS `RegExp`, which the client always compiles with the `u`
     * flag. Null when JS has no equivalent or could refuse a value that PCRE accepts.
     */
    protected static function jsPattern(string $pattern, string $modifiers): ?string
    {
        $out = '';
        $length = strlen($pattern);
        $inClass = false;
        $quantified = false;
        $multiline = str_contains($modifiers, 'm');
        $unicode = str_contains($modifiers, 'u');

        // V8 misses an emoji before a plain `$`, as in `/[^b]$/u`.
        $end = $unicode ? '(?=$)' : '$';

        // Without `u`, PCRE reads a non-ASCII character as several.
        if (! $unicode && (preg_match('/[^\x00-\x7F]/', $pattern) || (str_contains($modifiers, 'i') && preg_match(self::FOLDED, $pattern)))) {
            return null;
        }

        // Under `m`, JS's `^` and `$` also match at `\r`, U+2028 and U+2029, which a negative lookaround turns into a refusal.
        if ($multiline && preg_match('/\(\?<?!.*[$^]/s', $pattern)) {
            return null;
        }

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            $next = $pattern[$i + 1] ?? '';

            if ($char === '\\') {
                $i++;
                $quantified = false;

                if ($next === 'A' || $next === 'z') {
                    // Under `m`, JS's `^` and `$` match at every line; `\A` and `\z` do not.
                    if ($inClass || $multiline) {
                        return null;
                    }

                    $out .= $next === 'A' ? '^' : $end;

                    continue;
                }

                // Unicode-aware with PHP's `u` flag, but not with JS's.
                if ($unicode && ($next === 'b' ? ! $inClass : str_contains('dws', $next))) {
                    return null;
                }

                if ($next === 's') {
                    $out .= $inClass ? self::ASCII_WHITESPACE : '['.self::ASCII_WHITESPACE.']';

                    continue;
                }

                $escape = static::jsEscape(substr($pattern, $i), $inClass, $unicode);

                if ($escape === null) {
                    return null;
                }

                $out .= '\\'.$escape;
                $i += strlen($escape) - 1;

                continue;
            }

            if ($inClass) {
                if ($char === '[' && $next === ':') {
                    return null;
                }

                $inClass = $char !== ']';
                $out .= $char;

                continue;
            }

            if (! $unicode && ($char === '.' || ($char === '[' && $next === '^'))) {
                return null;
            }

            if ($char === '[') {
                $inClass = true;
                $quantified = false;

                // PCRE reads a leading `]` as a literal; in JS it ends the class unless escaped.
                preg_match('/^\^?\]?/', substr($pattern, $i + 1), $leading);
                $out .= '['.str_replace(']', '\]', $leading[0]);
                $i += strlen($leading[0]);

                continue;
            }

            // Possessive quantifiers, and groups that JS doesn't know.
            if (($char === '+' && $quantified) || preg_match('/^\(\?(?![:=!]|<[=!A-Za-z_])/', substr($pattern, $i))) {
                return null;
            }

            $quantified = in_array($char, ['*', '+', '?', '}'], true)
                && ! ($char === '?' && $i > 0 && $pattern[$i - 1] === '(');
            $out .= match (true) {
                $char === '$' && ! $multiline => str_contains($modifiers, 'D') ? $end : '(?=\n?$)',
                // JS's `.` also leaves out `\r`, U+2028 and U+2029.
                $char === '.' && ! str_contains($modifiers, 's') => '[^\n]',
                default => $char,
            };
        }

        return $out;
    }

    /**
     * The escape sequence that `$rest` starts with, or null when JS doesn't read it as PCRE does.
     */
    protected static function jsEscape(string $rest, bool $inClass, bool $unicode): ?string
    {
        $escapes = implode('|', [
            // Not `\D`, `\W`, `\S` and `\B`: without `u`, PCRE also matches them inside a non-ASCII character.
            '[bdwfnrt^$\\\\.*+?()[\]{}|\/]',
            'c[A-Za-z]',
            '0(?![0-9])',
            // Without `u`, `\p{..}` and `\x80` and up are about bytes in PCRE.
            $unicode ? 'x[0-9A-Fa-f]{2}|[pP]\{\^?[A-Za-z_]+(?:=[A-Za-z_]+)?\}' : 'x[0-7][0-9A-Fa-f]',
            $inClass ? '-' : 'k<[A-Za-z_][A-Za-z0-9_]*>|[1-9](?![0-9])',
        ]);

        return preg_match("/^(?:$escapes)/", $rest, $match) ? $match[0] : null;
    }

    /**
     * Reads one rule as Laravel does, which may give none or several. A rule in array form
     * (`['max', 5]`) counts by name only, and no submitted value can match a pure enum.
     *
     * @return list<mixed>
     */
    public static function read(mixed $rule, bool $nameOnly = false): array
    {
        if (is_array($rule)) {
            $rule = $rule[0] ?? null;
        }

        if ($rule instanceof Enum && ! is_subclass_of((fn () => $this->type)->call($rule), BackedEnum::class)) {
            return [];
        }

        // As in Laravel's `ValidationRuleParser`: only these hold several rules, separated by `|`.
        $composite = $rule instanceof ArrayRule || $rule instanceof Date || $rule instanceof Numeric || $rule instanceof StringRule;

        // The string form of these runs their condition, so one with a closure stays an object.
        $hasCondition = $rule instanceof RequiredIf || $rule instanceof RequiredUnless
            || $rule instanceof ExcludeIf || $rule instanceof ExcludeUnless
            || $rule instanceof ProhibitedIf || $rule instanceof ProhibitedUnless;

        if ($rule instanceof Stringable && (! $hasCondition || is_bool($rule->condition))) {
            try {
                $rule = (string) $rule;
            } catch (Throwable) {
                return [];
            }
        }

        // `Rule::requiredIf(false)` gives an empty string.
        if ($rule === null || $rule === '') {
            return [];
        }

        if (! is_string($rule)) {
            return [$rule];
        }

        $rules = $composite ? explode('|', $rule) : [$rule];

        return $nameOnly ? array_map(fn (string $rule) => static::split($rule)[0], $rules) : $rules;
    }

    /**
     * @param list<mixed> $rules
     *
     * @return list<mixed>
     */
    protected static function normalize(array $rules): array
    {
        return array_merge(...array_map(fn (mixed $rule) => static::read($rule), $rules));
    }

    /**
     * As in Laravel's `ValidationRuleParser`, `Required`, `required-if` and `int` are valid spellings.
     *
     * @return array{string, list<string>} [name, parameters]
     */
    protected static function split(string $rule): array
    {
        [$name, $arguments] = array_pad(explode(':', $rule, 2), 2, '');
        $name = Str::snake(Str::studly(trim($name)));
        $name = ['int' => 'integer', 'bool' => 'boolean'][$name] ?? $name;

        return [$name, match (true) {
            $arguments === '' => [],
            in_array($name, ['regex', 'not_regex'], true) => [$arguments],
            default => array_map('strval', str_getcsv($arguments, ',', '"', '')),
        }];
    }

    /**
     * Whether the rule may drop the field, or add rules that the client cannot see.
     */
    protected static function leavesFieldToServer(mixed $rule): bool
    {
        return $rule instanceof ConditionalRules || $rule instanceof ExcludeIf || $rule instanceof ExcludeUnless
            || (is_string($rule) && str_starts_with(static::split($rule)[0], 'exclude'));
    }

    /**
     * @param 'value'|'length'|'items'|null $space
     * @param 'min'|'gte'|'gt'|'max'|'lte'|'lt' $rule
     */
    protected static function bound(array &$hints, ?string $space, string $rule, int|float $value): void
    {
        if ($space === 'value') {
            $key = match ($rule) {
                'min', 'gte' => 'minimum',
                'max', 'lte' => 'maximum',
                'gt' => 'exclusiveMinimum',
                'lt' => 'exclusiveMaximum',
            };

            $hints[$key] = $value;
        } elseif ($space !== null && in_array($rule, ['min', 'max'], true)) {
            // Laravel never compares the number of `gt`, `gte`, `lt` and `lte` with a length or an item count.
            $hints[$rule.($space === 'items' ? 'Items' : 'Length')] = (int) ($rule === 'min' ? ceil($value) : floor($value));
        }
    }

    public static function fieldName(string $field): string
    {
        return Str::chopStart($field, ['attributes.', 'relationships.']);
    }

    /**
     * @return array{pattern: string, flags?: string}|null
     */
    protected static function pattern(string $regex): ?array
    {
        $regex = ltrim($regex);

        if ($regex === '' || ctype_alnum($regex[0]) || $regex[0] === '\\') {
            return null;
        }

        $end = strrpos($regex, self::BRACKETS[$regex[0]] ?? $regex[0]);

        if (! $end) {
            return null;
        }

        $modifiers = substr($regex, $end + 1);

        if (array_diff(str_split($modifiers), self::JS_FLAGS, ['D'])) {
            return null;
        }

        $pattern = static::jsPattern(substr($regex, 1, $end - 1), $modifiers);

        if ($pattern === null) {
            return null;
        }

        $flags = implode('', array_intersect(self::JS_FLAGS, str_split($modifiers)));

        return $flags === '' ? ['pattern' => $pattern] : ['pattern' => $pattern, 'flags' => $flags];
    }
}
