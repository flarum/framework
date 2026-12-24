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
 * Parses Laravel-style validation rules into descriptor constraint hints.
 *
 * Rules are the only source of constraints: a json-api-server type's own are
 * never enforced on write. Stringable rule objects (`Rule::in()`, `Rule::enum()`,
 * ...) are read through their string form; other rule objects and closures are
 * ignored, except by `requirements()`.
 *
 * @internal Not part of the extension API; use the extenders.
 */
class RuleHints
{
    /**
     * PCRE modifiers that mean the same thing as a JS `RegExp` flag of the same letter.
     */
    protected const array JS_FLAGS = ['i', 'm', 's', 'u'];

    protected const array BRACKETS = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'];

    /**
     * Escapes that a JS `RegExp` in unicode mode (the client always compiles with `u`)
     * reads the same way as PCRE. Everything else is either PCRE-only (`\Z`, `\h`,
     * `\R`, `\v`, `\N`, `\e`, `\a`, ...) or an identity escape that `u` mode rejects.
     * `\p`, `\x`, `\c`, `\k`, digits, `\b` and `-` are checked separately. `\s` is written out
     * as PCRE's characters. `\D`, `\W`, `\S` and `\B` are left out: without `u`, they also
     * match inside a non-ASCII character.
     */
    protected const string JS_ESCAPES = 'dwfnrt^$\\.*+?()[]{}|/';

    /**
     * Escapes that PHP's `u` flag makes Unicode-aware, and JS's does not.
     */
    protected const string UNICODE_ESCAPES = 'dDwWsSb';

    /**
     * The members of `\s` without `u`; JS's `\s` has more.
     */
    protected const string ASCII_WHITESPACE = ' \t-\r';

    /**
     * What JS could refuse under `i` without `u`, as it (always `u`) also reads U+017F as `s` and
     * U+212A as `k`: `\b`, and a negative lookaround for more than digits and hyphens.
     */
    protected const string FOLDED = '/\\\\b|\(\?<?!(?!(?:(?:\[[0-9-]+\]|[0-9-])[*+?]?)*\$?\))/';

    /**
     * Group openers after `(?` that JS reads the same way.
     */
    protected const array JS_GROUPS = [':', '=', '!', '<=', '<!'];

    /**
     * Laravel rule => descriptor format.
     */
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

    /**
     * Rules under which Laravel compares `min`/`max`/`size`/... against the value rather than a length.
     */
    protected const array NUMERIC_RULES = ['numeric', 'integer', 'decimal'];

    /**
     * Laravel rule => descriptor condition.
     */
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

    /**
     * Conditions on the value of one other field: only the first argument names a field.
     */
    protected const array VALUE_CONDITIONS = ['if', 'unless', 'ifAccepted', 'ifDeclined'];

    /**
     * Conditions whose remaining arguments are the values compared against.
     */
    protected const array VALUES_CONDITIONS = ['if', 'unless'];

    /**
     * Rules that are not about presence although their name starts with `required_`.
     */
    protected const array NOT_REQUIRED_RULES = ['required_array_keys'];

    /**
     * Rules that may drop the field from validated input, so the client cannot
     * predict whether the rules next to them apply.
     */
    protected const string EXCLUDE_PREFIX = 'exclude';

    /**
     * @see \Flarum\Api\Endpoint\Concerns\SavesAndValidatesData::assertDataValid()
     */
    protected const array FIELD_PREFIXES = ['attributes.', 'relationships.'];

    /**
     * Size rules (`min`, `max`, `size`, `between`, `gt`, ...) are read as Laravel
     * does: an item count for arrays, a value next to a `numeric`/`integer` rule, a
     * length for strings. Other kinds get none. `gt`, `gte`, `lt` and `lte` are only
     * described as a value: Laravel never compares them with a length or a count.
     * Those against another field are not described.
     *
     * Nothing is described next to an `exclude_*` rule or a `Rule::when()`: the
     * server may drop the field, or add a rule that changes how others are read.
     *
     * @param iterable<mixed>|string $rules
     * @param string $kind the descriptor field kind
     * @return array{required?: true, nullable?: true, filled?: true, present?: true, accepted?: true, declined?: true, format?: string, minLength?: int, maxLength?: int, minimum?: int|float, maximum?: int|float, exclusiveMinimum?: int|float, exclusiveMaximum?: int|float, multipleOf?: int|float, integer?: true, minItems?: int, maxItems?: int, items?: array{enum: list<string>}, enum?: list<string>, pattern?: string, patternFlags?: string, patterns?: list<array{pattern: string, flags?: string}>}
     */
    public static function parse(iterable|string $rules, string $kind = 'string'): array
    {
        $rules = static::normalize($rules);

        if (array_filter($rules, static::leavesFieldToServer(...))) {
            return [];
        }

        $rules = array_filter($rules, 'is_string');
        $names = static::ruleNames($rules);

        $space = match (true) {
            $kind === 'array' => 'items',
            array_intersect(self::NUMERIC_RULES, $names) !== [] => 'value',
            $kind === 'string' => 'length',
            default => null,
        };

        $hints = [];
        $patterns = [];

        foreach ($rules as $rule) {
            [$name, $parameters] = static::split($rule);

            switch ($name) {
                case 'required':
                    $hints['required'] = true;
                    break;

                case 'nullable':
                case 'filled':
                case 'present':
                case 'accepted':
                case 'declined':
                case 'integer':
                    $hints[$name] = true;
                    break;

                case 'multiple_of':
                    if (isset($parameters[0]) && is_numeric($parameters[0])) {
                        $hints['multipleOf'] = 0 + $parameters[0];
                    }
                    break;

                case 'min':
                case 'gte':
                case 'max':
                case 'lte':
                case 'gt':
                case 'lt':
                    if (isset($parameters[0]) && is_numeric($parameters[0])) {
                        static::bound($hints, $space, $name, 0 + $parameters[0]);
                    }
                    break;

                case 'size':
                    if (isset($parameters[0]) && is_numeric($parameters[0])) {
                        static::bound($hints, $space, 'min', 0 + $parameters[0]);
                        static::bound($hints, $space, 'max', 0 + $parameters[0]);
                    }
                    break;

                case 'between':
                    if (count($parameters) === 2 && is_numeric($parameters[0]) && is_numeric($parameters[1])) {
                        static::bound($hints, $space, 'min', 0 + $parameters[0]);
                        static::bound($hints, $space, 'max', 0 + $parameters[1]);
                    }
                    break;

                case 'digits':
                    if (isset($parameters[0]) && ctype_digit($parameters[0])) {
                        $patterns[] = ['pattern' => "^[0-9]{{$parameters[0]}}$"];
                    }
                    break;

                case 'digits_between':
                    if (count($parameters) === 2 && ctype_digit($parameters[0]) && ctype_digit($parameters[1])) {
                        $patterns[] = ['pattern' => "^[0-9]{{$parameters[0]},{$parameters[1]}}$"];
                    }
                    break;

                case 'in':
                    if ($parameters) {
                        // Laravel checks each item of an array value against the list.
                        if ($kind === 'array') {
                            $hints['items'] = ['enum' => $parameters];
                        } else {
                            $hints['enum'] = $parameters;
                        }
                    }
                    break;

                case 'regex':
                    $pattern = static::pattern($parameters[0] ?? '');

                    if ($pattern !== null) {
                        $patterns[] = $pattern[1] === ''
                            ? ['pattern' => $pattern[0]]
                            : ['pattern' => $pattern[0], 'flags' => $pattern[1]];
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

        return array_merge($hints, static::patternHints($patterns));
    }

    /**
     * Folds a list of patterns into `pattern` (+ `patternFlags`) when there is
     * one, or `patterns` when there are several; all must match.
     *
     * @param list<array{pattern: string, flags?: string}> $patterns
     * @return array{pattern?: string, patternFlags?: string, patterns?: list<array{pattern: string, flags?: string}>}
     */
    protected static function patternHints(array $patterns): array
    {
        if (count($patterns) > 1) {
            return ['patterns' => $patterns];
        }

        if (! $patterns) {
            return [];
        }

        $hints = ['pattern' => $patterns[0]['pattern']];

        if (($patterns[0]['flags'] ?? '') !== '') {
            $hints['patternFlags'] = $patterns[0]['flags'];
        }

        return $hints;
    }

    /**
     * Describes how the given rules require a field, for one write mode.
     *
     * - `always`: the plain `required` rule (or `Rule::requiredIf(true)`);
     * - `when`: Laravel's conditional required rules; the field is required when any holds;
     * - `undescribable`: a required-type rule the client cannot evaluate, such as
     *   `Rule::requiredIf(closure)`, an implicit rule object, a conditional rule
     *   read by name only, or any required rule next to an `exclude_*` rule; or a
     *   `Rule::when()`, which may also add `nullable`. The server decides.
     *
     * Next to `sometimes`, nothing is required: the rules only run when the field
     * is sent (`parse()` reports `required` as `filled` then). Only a `Rule::when()`
     * still counts, as it may decide whether a sent value can be empty.
     *
     * Field names are passed through, without core's `attributes.` / `relationships.`
     * prefix. A `null` compared value matches a null field and, for `unless` only, an
     * absent one: Laravel skips `required_if` when the other field is not sent.
     *
     * @param iterable<mixed>|string $rules evaluated rules for one mode
     * @param (callable(string, bool): bool)|null $resolves whether the client can judge a condition on the named field,
     *                                                      by its value (true) or its presence (false); a condition
     *                                                      with one it cannot judge is undescribable
     *
     * @return array{always: bool, when: list<array{rule: string, fields: list<string>, values?: list<string|null>}>, undescribable: bool}
     */
    public static function requirements(iterable|string $rules, ?callable $resolves = null): array
    {
        $rules = static::normalize($rules);
        $always = false;
        $when = [];
        $undescribable = $hasConditionalRules = static::hasConditionalRules($rules);
        $serverDecides = false;
        $sometimes = false;

        foreach ($rules as $rule) {
            if (static::leavesFieldToServer($rule)) {
                $serverDecides = true;

                continue;
            }

            if ($rule instanceof RequiredIf || $rule instanceof RequiredUnless) {
                $undescribable = true;

                continue;
            }

            // Implicit rules run even when the field is missing, so they may require it.
            if ($rule instanceof ImplicitRule || ($rule instanceof ValidationRule && ($rule->implicit ?? false) === true)) {
                $undescribable = true;

                continue;
            }

            if (! is_string($rule)) {
                continue;
            }

            [$name, $parameters] = static::split($rule);

            if ($name === 'required') {
                $always = true;

                continue;
            }

            if ($name === 'sometimes') {
                $sometimes = true;

                continue;
            }

            if (! str_starts_with($name, 'required_') || in_array($name, self::NOT_REQUIRED_RULES, true)) {
                continue;
            }

            $condition = self::REQUIRED_CONDITIONS[$name] ?? null;
            $minimum = in_array($condition, self::VALUES_CONDITIONS, true) ? 2 : 1;

            if ($condition === null || count($parameters) < $minimum) {
                $undescribable = true;

                continue;
            }

            $byValue = in_array($condition, self::VALUE_CONDITIONS, true);
            $references = $byValue ? [$parameters[0]] : $parameters;

            if ($resolves && array_filter($references, fn (string $reference) => $resolves($reference, $byValue)) !== $references) {
                $undescribable = true;

                continue;
            }

            $entry = ['rule' => $condition, 'fields' => array_map(static::fieldName(...), $references)];

            if (in_array($condition, self::VALUES_CONDITIONS, true)) {
                $entry['values'] = array_map(fn (string $value) => $value === 'null' ? null : $value, array_slice($parameters, 1));
            }

            $when[] = $entry;
        }

        if ($sometimes) {
            return ['always' => false, 'when' => [], 'undescribable' => $hasConditionalRules];
        }

        if ($serverDecides && ($always || $when)) {
            return ['always' => false, 'when' => [], 'undescribable' => true];
        }

        // An unconditional requirement makes the conditions moot.
        return ['always' => $always, 'when' => $always ? [] : $when, 'undescribable' => $undescribable];
    }

    /**
     * Whether a `Rule::when()` is among the rules.
     *
     * @param list<mixed> $rules
     */
    public static function hasConditionalRules(array $rules): bool
    {
        return array_filter($rules, fn (mixed $rule) => $rule instanceof ConditionalRules) !== [];
    }

    /**
     * @param iterable<mixed>|string $rules
     * @return list<string>
     */
    public static function ruleNames(iterable|string $rules): array
    {
        return array_values(array_map(
            fn (string $rule) => static::split($rule)[0],
            array_filter(static::normalize($rules), 'is_string')
        ));
    }

    /**
     * The parameters of each string rule that has some, by rule name (the first occurrence wins).
     *
     * @param iterable<mixed>|string $rules
     * @return array<string, list<string>>
     */
    public static function ruleParameters(iterable|string $rules): array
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
     * The descriptor constraint keys a Laravel rule produces, so a custom message
     * for the rule can be sent along with the constraint it explains. The caller
     * keeps the keys that are present for the field's kind.
     *
     * @return list<string>
     */
    public static function constraintKeys(string $rule): array
    {
        if (str_starts_with($rule, 'required_') && ! in_array($rule, self::NOT_REQUIRED_RULES, true)) {
            return ['required'];
        }

        $lower = ['minLength', 'minimum', 'minItems'];
        $upper = ['maxLength', 'maximum', 'maxItems'];

        return match ($rule) {
            // `parse()` reports it as `filled` next to `sometimes`.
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
     * Turns a PCRE pattern body into one a JS `RegExp` (in unicode mode) reads the
     * same way: `\A` and `\z` become `^` and `$`, a `$` that also matches before a
     * final newline becomes `(?=\n?$)`, and `.` and `\s` the characters PCRE means by
     * them. Returns null when JS could refuse a value that PCRE accepts, or when the
     * pattern uses a construct JS has no equivalent for (`\Z`, `\h`, `\R`, possessive
     * quantifiers, atomic groups, inline modifiers, POSIX classes, ...). Without `u`,
     * that is any pattern that can match a non-ASCII character, which PCRE reads as
     * several.
     *
     * @param string $flags the PCRE modifiers
     */
    protected static function jsPattern(string $pattern, string $flags = ''): ?string
    {
        $out = '';
        $length = strlen($pattern);
        $inClass = false;
        $quantified = false;
        $multiline = str_contains($flags, 'm');
        $unicode = str_contains($flags, 'u');

        // V8 misses an emoji before a plain `$`, as in `/[^b]$/u`.
        $end = $unicode ? '(?=$)' : '$';

        if (! $unicode && preg_match('/[^\x00-\x7F]/', $pattern)) {
            return null;
        }

        if (! $unicode && str_contains($flags, 'i') && preg_match(self::FOLDED, $pattern)) {
            return null;
        }

        // Under `m`, JS's `^` and `$` also match at `\r`, U+2028 and U+2029, which a negative lookaround turns into a refusal.
        if ($multiline && preg_match('/\(\?<?!.*[$^]/s', $pattern)) {
            return null;
        }

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '\\') {
                $next = $pattern[$i + 1] ?? '';
                $i++;
                $quantified = false;

                if ($next === 'A' || $next === 'z') {
                    // Under `m`, JS's `^`/`$` match at every line; PCRE's `\A`/`\z` do not.
                    if ($inClass || $multiline) {
                        return null;
                    }

                    $out .= $next === 'A' ? '^' : $end;

                    continue;
                }

                if ($unicode && str_contains(self::UNICODE_ESCAPES, $next) && ! ($inClass && $next === 'b')) {
                    return null;
                }

                if ($next === 's') {
                    $out .= $inClass ? self::ASCII_WHITESPACE : '['.self::ASCII_WHITESPACE.']';

                    continue;
                }

                $escape = static::jsEscape($pattern, $i, $inClass, $unicode);

                if ($escape === null) {
                    return null;
                }

                $out .= '\\'.$escape;
                $i += strlen($escape) - 1;

                continue;
            }

            if ($inClass) {
                if ($char === '[' && ($pattern[$i + 1] ?? '') === ':') {
                    return null;
                }

                if ($char === ']') {
                    $inClass = false;
                }

                $out .= $char;

                continue;
            }

            if (! $unicode && ($char === '.' || ($char === '[' && ($pattern[$i + 1] ?? '') === '^'))) {
                return null;
            }

            if ($char === '[') {
                $inClass = true;
                $out .= $char;

                // A leading `]` (or `^]`) is a literal.
                foreach (['^', ']'] as $literal) {
                    if (($pattern[$i + 1] ?? '') === $literal) {
                        $out .= $literal;
                        $i++;
                    }
                }

                $quantified = false;

                continue;
            }

            if ($char === '+' && $quantified) {
                return null;
            }

            if ($char === '(' && ($pattern[$i + 1] ?? '') === '?') {
                $rest = substr($pattern, $i + 2);
                $named = (bool) preg_match('/^<[A-Za-z_]/', $rest);
                $supported = array_filter(self::JS_GROUPS, fn (string $opener) => str_starts_with($rest, $opener));

                if (! $named && ! $supported) {
                    return null;
                }
            }

            $quantified = in_array($char, ['*', '+', '?', '}'], true)
                && ! ($char === '?' && $i > 0 && $pattern[$i - 1] === '(');
            $out .= match (true) {
                $char === '$' && ! $multiline => str_contains($flags, 'D') ? $end : '(?=\n?$)',
                // JS's `.` also leaves out `\r`, U+2028 and U+2029.
                $char === '.' && ! str_contains($flags, 's') => '[^\n]',
                default => $char,
            };
        }

        return $out;
    }

    /**
     * The escape sequence starting at `$i` (just after the backslash), when JS's
     * unicode mode reads it as PCRE does; null otherwise.
     */
    protected static function jsEscape(string $pattern, int $i, bool $inClass, bool $unicode): ?string
    {
        $next = $pattern[$i] ?? '';
        $rest = substr($pattern, $i);

        if ($next === '') {
            return null;
        }

        if (str_contains(self::JS_ESCAPES, $next)) {
            return $next;
        }

        return match (true) {
            $next === '-' => $inClass ? $next : null,
            $next === 'b' => $next,
            // Without `u`, PCRE matches `\p{..}` against bytes; JS (always `u`) against code points.
            $next === 'p' || $next === 'P' => $unicode && preg_match('/^[pP]\{\^?[A-Za-z_]+(=[A-Za-z_]+)?\}/', $rest, $m) ? $m[0] : null,
            // Without `u`, `\x80` and up are bytes in PCRE.
            $next === 'x' => preg_match($unicode ? '/^x[0-9A-Fa-f]{2}/' : '/^x[0-7][0-9A-Fa-f]/', $rest, $m) ? $m[0] : null,
            $next === 'c' => preg_match('/^c[A-Za-z]/', $rest, $m) ? $m[0] : null,
            $next === 'k' => ! $inClass && preg_match('/^k<[A-Za-z_][A-Za-z0-9_]*>/', $rest, $m) ? $m[0] : null,
            // `\0` is NUL in both, unless an octal escape follows; `\1`.. are backreferences outside a class.
            $next === '0' => ctype_digit($pattern[$i + 1] ?? '') ? null : $next,
            ctype_digit($next) => $inClass || ctype_digit($pattern[$i + 1] ?? '') ? null : $next,
            default => null,
        };
    }

    /**
     * Reads one rule as Laravel does: a rule object through its string form where
     * that is safe, as several rules when it holds several. Empty when the rule
     * says nothing.
     *
     * Objects whose string form runs a closure (`Rule::requiredIf(fn)`,
     * `Rule::excludeIf(fn)`, ...) are kept for `requirements()`, as is
     * `Rule::when()`. `Rule::enum()` is only read for backed enums, the only
     * ones a submitted value can match. A rule in array form (`['max', 5]`) is
     * always read by name only.
     *
     * @return list<mixed>
     */
    public static function read(mixed $rule, bool $nameOnly = false): array
    {
        if (is_array($rule)) {
            $rule = $rule[0] ?? null;
        }

        if ($rule instanceof Enum) {
            $type = (fn () => $this->type)->call($rule);

            if (! is_string($type) || ! is_subclass_of($type, BackedEnum::class)) {
                return [];
            }
        }

        // As in Laravel's `ValidationRuleParser`: only these hold several rules, separated by `|`.
        $composite = $rule instanceof ArrayRule || $rule instanceof Date || $rule instanceof Numeric || $rule instanceof StringRule;

        if ($rule instanceof Stringable && ! (static::isConditionRule($rule) && ! is_bool($rule->condition))) {
            try {
                $rule = (string) $rule;
            } catch (Throwable) {
                return [];
            }
        }

        // `Rule::requiredIf(false)` and friends stringify to nothing.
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
     * @param iterable<mixed>|string $rules
     * @return list<mixed>
     */
    protected static function normalize(iterable|string $rules): array
    {
        if (is_string($rules)) {
            $rules = explode('|', $rules);
        }

        $normalized = [];

        foreach ($rules as $rule) {
            array_push($normalized, ...static::read($rule));
        }

        return $normalized;
    }

    /**
     * As Laravel's `ValidationRuleParser` does: the name may be spelled `Required`,
     * `required-if` or `int`, and a regex is not split at its commas.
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
     * Laravel's rule objects whose string form depends on a public `$condition`
     * (a closure or a bool). Matched by class: a custom rule's `$condition` may
     * be protected or uninitialized.
     *
     * @phpstan-assert-if-true RequiredIf|RequiredUnless|ExcludeIf|ExcludeUnless|ProhibitedIf|ProhibitedUnless $rule
     */
    protected static function isConditionRule(mixed $rule): bool
    {
        return $rule instanceof RequiredIf || $rule instanceof RequiredUnless
            || $rule instanceof ExcludeIf || $rule instanceof ExcludeUnless
            || $rule instanceof ProhibitedIf || $rule instanceof ProhibitedUnless;
    }

    /**
     * Whether the rule may drop the field, or add rules that the client cannot see.
     */
    protected static function leavesFieldToServer(mixed $rule): bool
    {
        return $rule instanceof ConditionalRules || $rule instanceof ExcludeIf || $rule instanceof ExcludeUnless
            || (is_string($rule) && str_starts_with(static::split($rule)[0], self::EXCLUDE_PREFIX));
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

            return;
        }

        if ($space === null || ! in_array($rule, ['min', 'max'], true)) {
            return;
        }

        // Lengths and counts are whole numbers.
        $hints[$rule.($space === 'items' ? 'Items' : 'Length')] = (int) ($rule === 'min' ? ceil($value) : floor($value));
    }

    public static function fieldName(string $field): string
    {
        foreach (self::FIELD_PREFIXES as $prefix) {
            if (str_starts_with($field, $prefix)) {
                return substr($field, strlen($prefix));
            }
        }

        return $field;
    }

    /**
     * Splits a PHP regex into a JSON-schema style pattern and JS flags.
     *
     * Any delimiter PCRE accepts works, including paired brackets. Returns null
     * when the regex is malformed or uses a modifier or construct JS has no
     * equivalent for, so the client never validates against a pattern with a
     * different meaning.
     *
     * @return array{string, string}|null [pattern, flags]
     */
    protected static function pattern(string $regex): ?array
    {
        $regex = ltrim($regex);

        if (strlen($regex) < 2) {
            return null;
        }

        $delimiter = $regex[0];

        if (ctype_alnum($delimiter) || $delimiter === '\\') {
            return null;
        }

        $closing = self::BRACKETS[$delimiter] ?? $delimiter;
        $end = strrpos($regex, $closing);

        if ($end === false || $end === 0) {
            return null;
        }

        $modifiers = substr($regex, $end + 1);

        if (array_diff(str_split($modifiers, 1), self::JS_FLAGS, ['', 'D']) !== []) {
            return null;
        }

        $flags = implode('', array_intersect(self::JS_FLAGS, str_split($modifiers, 1)));
        $pattern = static::jsPattern(substr($regex, 1, $end - 1), $modifiers);

        return $pattern === null ? null : [$pattern, $flags];
    }
}
