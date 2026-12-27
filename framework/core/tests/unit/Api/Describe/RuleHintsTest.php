<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api\Describe;

use Closure;
use Flarum\Api\Describe\RuleHints;
use Flarum\Testing\unit\TestCase;
use Illuminate\Contracts\Validation\ImplicitRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\ExcludeIf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Stringable;

class RuleHintsTest extends TestCase
{
    public static function rules(): array
    {
        $unreadable = new class implements Stringable {
            public function __toString(): string
            {
                throw new RuntimeException('unreadable');
            }
        };
        $uninitialized = new class implements ValidationRule {
            public bool $condition;

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
            }
        };

        return [
            'presence and type' => [
                ['required', 'nullable', 'filled', 'present', 'accepted', 'declined', 'integer'],
                ['required' => true, 'nullable' => true, 'filled' => true, 'present' => true, 'accepted' => true, 'declined' => true, 'integer' => true],
            ],
            'required next to sometimes only forbids an empty value' => [['sometimes', 'required'], ['filled' => true]],
            'format with parameters' => [['email:rfc,dns'], ['format' => 'email']],
            'format with another name' => [['url'], ['format' => 'uri']],
            'never published' => [[Rule::notIn(['x']), 'exists:groups,name_singular'], []],

            'length' => [['min:3', 'max:30'], ['minLength' => 3, 'maxLength' => 30]],
            'exact length' => [['size:4'], ['minLength' => 4, 'maxLength' => 4]],
            'value' => [['numeric', 'between:0.5,5'], ['minimum' => 0.5, 'maximum' => 5]],
            'value in other spellings' => [[' Numeric', 'Min :3'], ['minimum' => 3]],
            'value by an alias' => [['max:9', 'int'], ['maximum' => 9, 'integer' => true]],
            'value by a rule in array form' => [[['numeric'], 'max:9'], ['maximum' => 9]],
            'value by an object that holds several rules' => [[Rule::numeric()->min(5), 'max:9'], ['minimum' => 5, 'maximum' => 9]],
            'value comparisons' => [
                ['numeric', 'gt:0', 'gte:1', 'lt:10', 'lte:9.5', 'multiple_of:5'],
                ['exclusiveMinimum' => 0, 'minimum' => 1, 'exclusiveMaximum' => 10, 'maximum' => 9.5, 'multipleOf' => 5],
            ],
            'comparison with another field' => [['numeric', 'gt:other'], []],
            'comparison without a numeric rule' => [['gt:2', 'lte:9'], []],
            'number of items' => [['min:1', 'max:3'], ['minItems' => 1, 'maxItems' => 3], 'array'],
            'size of a numeric field without a numeric rule' => [['max:5'], [], 'integer'],

            'list' => [[Rule::in(['a', 'b"c'])], ['enum' => ['a', 'b"c']]],
            'list for items' => [['in:a,b'], ['items' => ['enum' => ['a', 'b']]], 'array'],
            'backed enum' => [[Rule::enum(RuleHintsColour::class)], ['enum' => ['r', 'g']]],
            'pure enum' => [[Rule::enum(RuleHintsSuit::class)], []],

            'digits' => [['digits:4'], ['pattern' => '^[0-9]{4}$']],
            'several patterns' => [
                ['regex:/^1/i', 'regex:/^a++/', 'digits_between:2,6'],
                ['patterns' => [['pattern' => '^1', 'flags' => 'i'], ['pattern' => '^[0-9]{2,6}$']]],
            ],

            'the server may drop the field' => [['email', 'exclude_if:type,a'], []],
            'the server may add rules' => [['min:3', Rule::when(true, ['numeric'])], []],
            'an unreadable rule object drops only itself' => [[$unreadable, $uninitialized, 'max:5'], ['maxLength' => 5]],
        ];
    }

    #[Test]
    #[DataProvider('rules')]
    public function rules_become_hints(array $rules, array $hints, string $kind = 'string')
    {
        $this->assertSame($hints, RuleHints::parse($rules, $kind));
    }

    #[Test]
    public function conditional_required_rules_become_conditions()
    {
        $this->assertSame([
            'always' => false,
            'when' => [
                ['rule' => 'with', 'fields' => ['a', 'b', 'c']],
                ['rule' => 'withAll', 'fields' => ['a', 'b']],
                ['rule' => 'without', 'fields' => ['a']],
                ['rule' => 'withoutAll', 'fields' => ['a', 'b']],
                ['rule' => 'if', 'fields' => ['type'], 'values' => ['x,y', null, ' A b']],
                ['rule' => 'unless', 'fields' => ['type'], 'values' => ['x']],
                ['rule' => 'ifAccepted', 'fields' => ['terms']],
                ['rule' => 'ifDeclined', 'fields' => ['terms']],
            ],
            'undescribable' => false,
        ], RuleHints::requirements([
            'required_with:attributes.a,relationships.b,c',
            'required_with_all:a,b',
            'required_without:a',
            'required_without_all:a,b',
            'requiredIf:attributes.type,"x,y",null, A b',
            'required_unless:type,x',
            'required_if_accepted:terms',
            'required_if_declined:terms',
        ]));
    }

    public static function requirements(): array
    {
        $implicit = new class implements ImplicitRule {
            public function passes($attribute, $value)
            {
                return true;
            }

            public function message()
            {
                return '';
            }
        };

        return [
            'required' => [['Required', 'required_with:a'], 'always'],
            'required by an object' => [[Rule::requiredIf(true)], 'always'],
            'required next to an exclude that never applies' => [[new ExcludeIf(false), 'required'], 'always'],

            'not required' => [['nullable', 'required_array_keys:a', Rule::requiredIf(false)], 'no'],
            'a name Laravel does not read as required' => [['REQUIRED'], 'no'],
            'sometimes' => [['sometimes', 'required'], 'no'],
            'exclude alone' => [['exclude_if:type,a', 'max:5'], 'no'],

            'closure' => [[Rule::requiredIf(fn () => false)], 'server decides'],
            'implicit rule object' => [[$implicit], 'server decides'],
            'unknown required rule' => [['required_something:a'], 'server decides'],
            'required_if without values' => [['required_if:type'], 'server decides'],
            'required next to exclude' => [['exclude_if:type,a', 'required'], 'server decides'],
            'condition next to an exclude closure' => [['required_with:a', new ExcludeIf(fn () => false)], 'server decides'],
            'required next to Rule::when' => [[Rule::when(true, ['sometimes']), 'required'], 'server decides'],
            'sometimes next to Rule::when' => [['sometimes', Rule::when(true, ['nullable'])], 'server decides'],
        ];
    }

    #[Test]
    #[DataProvider('requirements')]
    public function rules_decide_whether_a_field_is_required(array $rules, string $required)
    {
        $this->assertSame(
            ['always' => $required === 'always', 'when' => [], 'undescribable' => $required === 'server decides'],
            RuleHints::requirements($rules)
        );
    }

    #[Test]
    public function an_unresolved_condition_is_left_to_the_server()
    {
        $this->assertSame(
            ['always' => false, 'when' => [['rule' => 'with', 'fields' => ['b']]], 'undescribable' => true],
            RuleHints::requirements(['required_with:b,a', 'required_with:b'], fn (string $reference) => $reference !== 'a')
        );
    }

    public static function translatablePatterns(): array
    {
        return [
            'flags' => ['/^a+/imsu', '^a+', 'imsu'],
            'other delimiter, D' => ['~^a/b$~iD', '^a/b$', 'i'],
            'bracket delimiters' => ['(^(a)$)D', '^(a)$'],
            '$ before a final newline' => ['/^(?!b$)[$]\$/', '^(?!b(?=\n?$))[$]\$'],
            '$ under m' => ['/^a$/m', '^a$', 'm'],
            '\A and \z' => ['/\Aa+\z/u', '^a+(?=$)', 'u'],
            'a literal backslash before A' => ['/\\\\A/', '\\\\A'],
            'dot' => ['/^.{3,}/u', '^[^\n]{3,}', 'u'],
            'dot under s' => ['/^.+/su', '^.+', 'su'],
            '\s' => ['/^(?![a-z]*\s)[a-z\s-]/', '^(?![a-z]*[ \t-\r])[a-z \t-\r-]'],
            'ASCII class without u' => ['/^[\w.-]{2,}/', '^[\w.-]{2,}'],
            'non-ASCII class under u' => ['/^[^<>é]{2}/u', '^[^<>é]{2}', 'u'],
            'property escape under u' => ['/^\p{L}\P{Lu}/u', '^\p{L}\P{Lu}', 'u'],
            'ASCII lookahead under i' => ['/^(?!-)(?![0-9]+-)[a-z0-9-]+$/iD', '^(?!-)(?![0-9]+-)[a-z0-9-]+$', 'i'],
            'lookahead for a letter under iu' => ['/^(?!s)a/iu', '^(?!s)a', 'iu'],
            'lookahead under m' => ['/^(?!b)[a-z]/m', '^(?!b)[a-z]', 'm'],
            'leading ] in a class' => ['/^[][a-z]+/', '^[\][a-z]+'],
            'leading ^] in a class' => ['/^[^]a]+/u', '^[^\]a]+', 'u'],
            'groups and quantifiers' => [
                '/^(?:a|b)(?=c)(?!d)(?<=e)(?<!f)(?<name>g)[+*?]a+?b*c{2}/',
                '^(?:a|b)(?=c)(?!d)(?<=e)(?<!f)(?<name>g)[+*?]a+?b*c{2}',
            ],
            'escapes' => [
                '/^\d\w\.\/\(\)[\-\]\b]\x41\cJ\0(a)\1(?<n>b)\k<n>\bz/',
                '^\d\w\.\/\(\)[\-\]\b]\x41\cJ\0(a)\1(?<n>b)\k<n>\bz',
            ],
        ];
    }

    #[Test]
    #[DataProvider('translatablePatterns')]
    public function a_regex_is_translated_for_js(string $regex, string $pattern, ?string $flags = null)
    {
        $this->assertSame(
            ['pattern' => $pattern] + ($flags ? ['patternFlags' => $flags] : []),
            RuleHints::parse(["regex:$regex"])
        );
    }

    public static function untranslatablePatterns(): array
    {
        return [
            'no end delimiter' => ['/^a'],
            'no delimiters' => ['abca'],
            'a flag JS lacks' => ['/^a+/x'],
            'possessive quantifier' => ['/^a++/'],
            'atomic group' => ['/^(?>a|b)/'],
            'posix class' => ['/[[:alpha:]]/'],
            'an escape JS lacks' => ['/^\h+/'],
            'an escape JS reads differently' => ['/a\vb/'],
            '\A in a class' => ['/[\A]/'],
            '\z under m' => ['/^a\z/m'],
            '\pL shorthand' => ['/^\pL+/u'],
            '\x{..}' => ['/\x{41}/'],
            '\- outside a class' => ['/a\-b/'],
            'octal' => ['/\012/'],
            'backreference in a class' => ['/(a)[\1]/'],
            'Unicode-aware \w' => ['/^\w+/u'],
            'Unicode-aware \d' => ['/^\d+/u'],
            'Unicode-aware \s' => ['/^\s/u'],
            'Unicode-aware \b' => ['/^é\b/u'],
            '\p without u' => ['/^\p{L}+/'],
            'dot without u' => ['/^.{2,}/'],
            'negated class without u' => ['/^[^<>]{2}/'],
            'negated escape without u' => ['/^\W{2}/'],
            'non-ASCII without u' => ['/^[éè]{2}/'],
            'high byte without u' => ['/^[\x80-\xff]+/'],
            '\b under i' => ['/^s\b/i'],
            'lookbehind for a letter under i' => ['/(?<!k)a/i'],
            'lookahead for a range under i' => ['/^a(?![ -~])/i'],
            'lookahead for $ under m' => ['/^a(?!$)/m'],
            'lookbehind for ^ under m' => ['/(?<!^)a/m'],
        ];
    }

    #[Test]
    #[DataProvider('untranslatablePatterns')]
    public function a_regex_that_js_could_read_differently_is_left_to_the_server(string $regex)
    {
        $this->assertSame([], RuleHints::parse(["regex:$regex"]));
    }
}

enum RuleHintsColour: string
{
    case Red = 'r';
    case Green = 'g';
}

enum RuleHintsSuit
{
    case Hearts;
}
