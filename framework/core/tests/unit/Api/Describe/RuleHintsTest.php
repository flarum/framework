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
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\ExcludeIf;
use Illuminate\Validation\Rules\ExcludeUnless;
use Illuminate\Validation\Rules\RequiredWith;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use stdClass;
use Stringable;

class RuleHintsTest extends TestCase
{
    private function validator(array $data, array $rules): Validator
    {
        return (new Factory(new Translator(new ArrayLoader, 'en')))->make($data, $rules);
    }

    #[Test]
    public function maps_string_rules_to_hints()
    {
        $hints = RuleHints::parse([
            'required',
            'email:filter',
            'max:30',
            'min:3',
            'in:a,b',
            'regex:/^(?![0-9]*$)[a-z0-9_-]+$/iD',
        ]);

        $this->assertSame([
            'required' => true,
            'format' => 'email',
            'maxLength' => 30,
            'minLength' => 3,
            'enum' => ['a', 'b'],
            'pattern' => '^(?![0-9]*$)[a-z0-9_-]+$',
            'patternFlags' => 'i',
        ], $hints);
    }

    #[Test]
    public function min_and_max_map_to_minimum_and_maximum_for_integers()
    {
        $this->assertSame(['integer' => true, 'minimum' => 1, 'maximum' => 9], RuleHints::parse(['integer', 'min:1', 'max:9'], 'integer'));
    }

    #[Test]
    public function min_and_max_map_to_minimum_and_maximum_for_numbers()
    {
        $this->assertSame(['minimum' => 0.5, 'maximum' => 10], RuleHints::parse(['numeric', 'min:0.5', 'max:10'], 'number'));
    }

    #[Test]
    public function size_rules_on_a_numeric_kind_without_a_numeric_rule_are_left_to_the_server()
    {
        $this->assertTrue($this->validator(['x' => 12], ['x' => ['max:5']])->passes());
        $this->assertSame([], RuleHints::parse(['max:5'], 'integer'));
        $this->assertSame([], RuleHints::parse(['between:1,5'], 'number'));
    }

    #[Test]
    public function min_and_max_map_to_item_counts_for_arrays()
    {
        $this->assertSame(['minItems' => 1, 'maxItems' => 3], RuleHints::parse(['min:1', 'max:3'], 'array'));
    }

    #[Test]
    public function min_and_max_are_ignored_for_kinds_without_a_length()
    {
        $this->assertSame([], RuleHints::parse(['min:1', 'max:3'], 'boolean'));
    }

    #[Test]
    public function url_maps_to_the_uri_format()
    {
        $this->assertSame(['format' => 'uri'], RuleHints::parse(['url']));
    }

    #[Test]
    public function only_the_exact_required_rule_is_required()
    {
        $this->assertSame([], RuleHints::parse(['required_with:foo', 'required_if:a,b', 'required_without:bar']));
    }

    #[Test]
    public function all_js_compatible_regex_flags_are_kept()
    {
        $this->assertSame(['pattern' => '^a+$', 'patternFlags' => 'imsu'], RuleHints::parse(['regex:/^a+$/imsu']));
    }

    #[Test]
    public function a_regex_with_a_flag_js_cannot_use_has_no_pattern()
    {
        $this->assertSame([], RuleHints::parse(['regex:/^a+$/x']));
        $this->assertSame([], RuleHints::parse(['regex:/^a+$/iU']));
    }

    #[Test]
    public function the_dollar_end_only_modifier_is_dropped_from_the_flags()
    {
        $this->assertSame(['pattern' => '^a+$'], RuleHints::parse(['regex:/^a+$/D']));
        $this->assertSame(['pattern' => '^a+$', 'patternFlags' => 'i'], RuleHints::parse(['regex:/^a+$/iD']));
    }

    #[Test]
    public function a_regex_with_a_non_slash_delimiter_is_stripped()
    {
        $this->assertSame(['pattern' => '^a$'], RuleHints::parse(['regex:#^a$#D']));
        $this->assertSame(['pattern' => '^a/b$', 'patternFlags' => 'i'], RuleHints::parse(['regex:~^a/b$~iD']));
    }

    #[Test]
    public function a_regex_with_bracket_delimiters_is_stripped()
    {
        $this->assertSame(['pattern' => '^a$'], RuleHints::parse(['regex:{^a$}D']));
        $this->assertSame(['pattern' => '^(a)$', 'patternFlags' => 'i'], RuleHints::parse(['regex:(^(a)$)iD']));
    }

    #[Test]
    public function a_malformed_regex_has_no_pattern()
    {
        $this->assertSame([], RuleHints::parse(['regex:/^a']));
        $this->assertSame([], RuleHints::parse(['regex:a']));
    }

    #[Test]
    public function ignores_rule_objects_and_closures()
    {
        $hints = RuleHints::parse([new stdClass, fn () => true]);

        $this->assertSame([], $hints);
    }

    #[Test]
    public function strips_quotes_from_in_values()
    {
        $this->assertSame(['enum' => ['a', 'b']], RuleHints::parse(['in:"a","b"']));
    }

    #[Test]
    public function nullable_filled_and_present_are_hints()
    {
        $this->assertSame(['nullable' => true, 'filled' => true, 'present' => true], RuleHints::parse(['nullable', 'filled', 'present']));
    }

    #[Test]
    public function the_plain_required_rule_is_always_required()
    {
        $this->assertSame(['always' => true, 'when' => [], 'undescribable' => false], RuleHints::requirements(['required', 'max:5']));
    }

    #[Test]
    public function no_required_rule_is_not_required()
    {
        $this->assertSame(['always' => false, 'when' => [], 'undescribable' => false], RuleHints::requirements(['max:5', 'nullable', 'required_array_keys:a']));
    }

    public static function conditions(): array
    {
        return [
            'with' => ['required_with:a,b', ['rule' => 'with', 'fields' => ['a', 'b']]],
            'withAll' => ['required_with_all:a,b', ['rule' => 'withAll', 'fields' => ['a', 'b']]],
            'without' => ['required_without:a', ['rule' => 'without', 'fields' => ['a']]],
            'withoutAll' => ['required_without_all:a,b', ['rule' => 'withoutAll', 'fields' => ['a', 'b']]],
            'if' => ['required_if:type,a', ['rule' => 'if', 'fields' => ['type'], 'values' => ['a']]],
            'if with commas' => ['required_if:type,a,b', ['rule' => 'if', 'fields' => ['type'], 'values' => ['a', 'b']]],
            'unless' => ['required_unless:type,a,b', ['rule' => 'unless', 'fields' => ['type'], 'values' => ['a', 'b']]],
            'ifAccepted' => ['required_if_accepted:terms', ['rule' => 'ifAccepted', 'fields' => ['terms']]],
            'ifDeclined' => ['required_if_declined:terms', ['rule' => 'ifDeclined', 'fields' => ['terms']]],
        ];
    }

    #[Test]
    #[DataProvider('conditions')]
    public function each_conditional_required_rule_is_a_condition(string $rule, array $condition)
    {
        $this->assertSame(['always' => false, 'when' => [$condition], 'undescribable' => false], RuleHints::requirements([$rule]));
    }

    #[Test]
    public function several_conditions_are_kept_in_order()
    {
        $this->assertSame([
            ['rule' => 'without', 'fields' => ['token']],
            ['rule' => 'if', 'fields' => ['type'], 'values' => ['a', 'b']],
        ], RuleHints::requirements(['required_without:token', 'required_if:type,a,b'])['when']);
    }

    #[Test]
    public function quoted_values_are_unquoted()
    {
        $this->assertSame(
            [['rule' => 'if', 'fields' => ['type'], 'values' => ['a,b', 'c']]],
            RuleHints::requirements(['required_if:type,"a,b",c'])['when']
        );
    }

    #[Test]
    public function the_plain_required_rule_makes_conditions_moot()
    {
        $this->assertSame(['always' => true, 'when' => [], 'undescribable' => false], RuleHints::requirements(['required_with:a', 'required']));
    }

    #[Test]
    public function a_required_if_rule_object_with_a_boolean_is_resolved()
    {
        $this->assertTrue(RuleHints::requirements([Rule::requiredIf(true)])['always']);
        $this->assertSame(['always' => false, 'when' => [], 'undescribable' => false], RuleHints::requirements([Rule::requiredIf(false)]));
    }

    public static function undescribable(): array
    {
        return [
            'requiredIf closure' => [[Rule::requiredIf(fn () => true)]],
            'implicit rule object' => [[new class implements ImplicitRule {
                public function passes($attribute, $value)
                {
                    return true;
                }

                public function message()
                {
                    return '';
                }
            }]],
            'unknown required rule' => [['required_something:a']],
            'required_if without values' => [['required_if:type']],
            'required with exclude' => [['exclude_if:type,a', 'required']],
            'condition with exclude' => [['required_with:a', 'exclude_without:b']],
        ];
    }

    #[Test]
    #[DataProvider('undescribable')]
    public function a_required_rule_that_cannot_be_described_is_marked(array $rules)
    {
        $requirements = RuleHints::requirements($rules);

        $this->assertTrue($requirements['undescribable']);
        $this->assertFalse($requirements['always']);
        $this->assertSame([], $requirements['when']);
    }

    #[Test]
    public function an_exclude_rule_alone_is_not_a_requirement()
    {
        $this->assertSame(['always' => false, 'when' => [], 'undescribable' => false], RuleHints::requirements(['exclude_if:type,a', 'max:5']));
    }

    public static function formats(): array
    {
        return [
            'uuid' => ['uuid', 'uuid'],
            'ulid' => ['ulid', 'ulid'],
            'ip' => ['ip', 'ip'],
            'ipv4' => ['ipv4', 'ipv4'],
            'ipv6' => ['ipv6', 'ipv6'],
            'hex_color' => ['hex_color', 'hex-color'],
            'email' => ['email:rfc,dns', 'email'],
        ];
    }

    #[Test]
    #[DataProvider('formats')]
    public function format_rules_map_to_formats(string $rule, string $format)
    {
        $this->assertSame(['format' => $format], RuleHints::parse([$rule]));
    }

    #[Test]
    public function size_sets_both_bounds_per_kind()
    {
        $this->assertSame(['minLength' => 4, 'maxLength' => 4], RuleHints::parse(['size:4']));
        $this->assertSame(['integer' => true, 'minimum' => 4, 'maximum' => 4], RuleHints::parse(['integer', 'size:4'], 'integer'));
        $this->assertSame(['minItems' => 2, 'maxItems' => 2], RuleHints::parse(['size:2'], 'array'));
    }

    #[Test]
    public function between_sets_both_bounds_per_kind()
    {
        $this->assertSame(['minLength' => 2, 'maxLength' => 5], RuleHints::parse(['between:2,5']));
        $this->assertSame(['minimum' => 0.5, 'maximum' => 5], RuleHints::parse(['numeric', 'between:0.5,5'], 'number'));
        $this->assertSame(['minItems' => 1, 'maxItems' => 3], RuleHints::parse(['between:1,3'], 'array'));
    }

    #[Test]
    public function a_numeric_rule_makes_size_rules_value_bounds_on_a_string_field()
    {
        $this->assertSame(['minimum' => 1, 'maximum' => 9], RuleHints::parse(['numeric', 'min:1', 'max:9']));
        $this->assertSame(['minimum' => 3, 'maximum' => 3, 'integer' => true], RuleHints::parse(['size:3', 'integer']));
    }

    #[Test]
    public function digits_map_to_patterns()
    {
        $this->assertSame(['pattern' => '^[0-9]{4}$'], RuleHints::parse(['digits:4']));
        $this->assertSame(['pattern' => '^[0-9]{2,6}$'], RuleHints::parse(['digits_between:2,6']));
    }

    #[Test]
    public function numeric_comparisons_map_to_bounds()
    {
        $this->assertSame(
            ['exclusiveMinimum' => 0, 'minimum' => 1, 'exclusiveMaximum' => 10, 'maximum' => 9.5],
            RuleHints::parse(['numeric', 'gt:0', 'gte:1', 'lt:10', 'lte:9.5'], 'number')
        );
    }

    #[Test]
    public function comparisons_without_a_numeric_rule_are_left_to_the_server()
    {
        // The value counts, not the length.
        $this->assertTrue($this->validator(['x' => '7'], ['x' => ['gt:2', 'lt:10']])->passes());
        $this->assertTrue($this->validator(['x' => 'abcd'], ['x' => ['gt:2']])->fails());
        $this->assertSame([], RuleHints::parse(['gt:2', 'gte:3', 'lt:10', 'lte:9']));

        $this->assertTrue($this->validator(['x' => ['a', 'b', 'c']], ['x' => ['gt:2']])->fails());
        $this->assertSame([], RuleHints::parse(['gt:2', 'gte:3', 'lt:10', 'lte:9'], 'array'));
    }

    #[Test]
    public function comparisons_against_another_field_are_ignored()
    {
        $this->assertSame([], RuleHints::parse(['numeric', 'gt:other', 'lte:attributes.max'], 'integer'));
    }

    #[Test]
    public function not_in_is_never_described_and_is_left_to_the_server()
    {
        $this->assertSame([], RuleHints::parse(['not_in:a,b']));
        $this->assertSame([], RuleHints::parse([Rule::notIn(['x'])]));
    }

    #[Test]
    public function only_the_name_of_a_computed_rule_is_read()
    {
        $this->assertSame(['max'], RuleHints::read('max:5', true));
        $this->assertSame(['regex'], RuleHints::read('regex:/a|required/', true));
        $this->assertSame(['in'], RuleHints::read(Rule::enum(RuleHintsColour::class), true));
        $this->assertSame(['required_with'], RuleHints::read(new RequiredWith('other'), true));
        $this->assertSame(['numeric', 'min'], RuleHints::read(Rule::numeric()->min(5), true));
    }

    #[Test]
    public function a_rule_object_that_holds_several_rules_is_read_as_each_of_them()
    {
        $this->assertSame(['minimum' => 5, 'maximum' => 9], RuleHints::parse([Rule::numeric()->min(5), 'max:9']));
    }

    #[Test]
    public function a_rule_in_array_form_is_read_by_name()
    {
        $this->assertSame(['maximum' => 9], RuleHints::parse([['numeric'], 'max:9']));
        $this->assertTrue(RuleHints::requirements([['required_if', 'type', 'a']])['undescribable']);
        $this->assertSame([], RuleHints::read([]));
    }

    #[Test]
    public function a_rule_object_is_cast_once()
    {
        $rule = new class implements Stringable {
            public int $casts = 0;

            public function __toString(): string
            {
                $this->casts++;

                return 'in:a,b';
            }
        };

        $this->assertSame(['enum' => ['a', 'b']], RuleHints::parse(RuleHints::read($rule)));
        $this->assertSame(1, $rule->casts);
    }

    #[Test]
    public function a_rule_object_whose_cast_throws_drops_only_that_rule()
    {
        $rule = new class implements Stringable {
            public function __toString(): string
            {
                throw new RuntimeException('unreadable');
            }
        };

        $this->assertSame([], RuleHints::read($rule));
        $this->assertSame(['maxLength' => 5], RuleHints::parse([$rule, 'max:5']));
    }

    #[Test]
    public function rules_that_only_the_server_can_evaluate_are_not_cast()
    {
        $throws = fn () => throw new RuntimeException('evaluated');

        foreach ([Rule::requiredIf($throws), Rule::excludeIf($throws), Rule::when($throws, ['in:a'])] as $rule) {
            $this->assertSame([$rule], RuleHints::read($rule));
        }
    }

    #[Test]
    public function in_on_an_array_constrains_its_items()
    {
        $this->assertSame(['items' => ['enum' => ['a', 'b']]], RuleHints::parse(['in:a,b'], 'array'));
    }

    #[Test]
    public function accepted_and_declined_are_hints()
    {
        $this->assertSame(['accepted' => true], RuleHints::parse(['accepted'], 'boolean'));
        $this->assertSame(['declined' => true], RuleHints::parse(['declined'], 'boolean'));
    }

    #[Test]
    public function the_integer_check_comes_from_the_rule_and_not_the_kind()
    {
        $this->assertSame(['integer' => true], RuleHints::parse(['integer'], 'number'));
        $this->assertSame([], RuleHints::parse(['numeric'], 'integer'));
    }

    #[Test]
    public function distinct_is_left_to_the_server_as_it_checks_nothing_on_the_array_itself()
    {
        $this->assertTrue($this->validator(['x' => ['a', 'a']], ['x' => ['distinct']])->passes());
        $this->assertSame([], RuleHints::parse(['distinct'], 'array'));
    }

    #[Test]
    public function multiple_of_maps_to_its_keyword()
    {
        $this->assertSame(['multipleOf' => 5], RuleHints::parse(['multiple_of:5'], 'integer'));
    }

    #[Test]
    public function in_rule_objects_are_read_through_their_string_form()
    {
        $this->assertSame(['enum' => ['a', 'b"c']], RuleHints::parse([Rule::in(['a', 'b"c'])]));
    }

    #[Test]
    public function a_backed_enum_rule_maps_to_its_case_values()
    {
        $this->assertSame(['enum' => ['r', 'g', 'b']], RuleHints::parse([Rule::enum(RuleHintsColour::class)]));
        $this->assertSame(['enum' => ['g']], RuleHints::parse([Rule::enum(RuleHintsColour::class)->only(RuleHintsColour::Green)]));
        $this->assertSame(['enum' => ['r', 'b']], RuleHints::parse([Rule::enum(RuleHintsColour::class)->except([RuleHintsColour::Green])]));
    }

    #[Test]
    public function a_pure_enum_rule_is_ignored()
    {
        $this->assertSame([], RuleHints::parse([Rule::enum(RuleHintsSuit::class)]));
    }

    #[Test]
    public function a_rule_object_whose_string_form_runs_a_closure_is_not_stringified()
    {
        $called = false;

        RuleHints::parse([Rule::requiredIf(function () use (&$called) {
            return $called = true;
        })]);

        $this->assertFalse($called);
    }

    #[Test]
    public function sometimes_with_required_is_filled()
    {
        $this->assertSame(['filled' => true], RuleHints::parse(['sometimes', 'required']));
        $this->assertSame(['always' => false, 'when' => [], 'undescribable' => false], RuleHints::requirements(['sometimes', 'required']));
    }

    #[Test]
    public function several_regexes_are_all_kept()
    {
        $this->assertSame(
            ['patterns' => [['pattern' => '^a', 'flags' => 'i'], ['pattern' => 'b$']]],
            RuleHints::parse(['regex:/^a/i', 'regex:/b$/D'])
        );
    }

    #[Test]
    public function a_regex_and_digits_rule_are_both_kept()
    {
        $this->assertSame(
            ['patterns' => [['pattern' => '^1'], ['pattern' => '^[0-9]{3}$']]],
            RuleHints::parse(['regex:/^1/', 'digits:3'])
        );
    }

    #[Test]
    public function string_anchors_are_translated()
    {
        $this->assertSame(['pattern' => '^a+(?=$)', 'patternFlags' => 'u'], RuleHints::parse(['regex:/\Aa+\z/u']));
        // An escaped backslash before `A` is a literal backslash and `A`.
        $this->assertSame(['pattern' => '\\\\A'], RuleHints::parse(['regex:/\\\\A/']));
    }

    public static function pcreOnly(): array
    {
        return [
            '\Z' => ['/^a\Z/'],
            'possessive +' => ['/^a++$/'],
            'possessive *' => ['/^a*+$/'],
            'possessive ?' => ['/^a?+$/'],
            'atomic group' => ['/^(?>a|b)$/'],
            'inline modifier' => ['/(?i)abc/'],
            'scoped modifier' => ['/(?i:abc)/'],
            '\h' => ['/^\h+$/'],
            '\R' => ['/a\Rb/'],
            'posix class' => ['/[[:alpha:]]/'],
            '\A in a class' => ['/[\A]/'],
            '\A under m' => ['/\Aa$/m'],
            '\z under m' => ['/^a\z/m'],
            '\p without u' => ['/^\p{L}+$/'],
            '\pL shorthand' => ['/^\pL+$/u'],
            '\v' => ['/a\vb/'],
            '\N' => ['/a\Nb/'],
            '\e' => ['/a\eb/'],
            '\a' => ['/a\ab/'],
            '\x{..}' => ['/\x{41}/'],
            'identity escape of a letter' => ['/\y/'],
            'identity escape of a non-syntax char' => ['/a\@b/'],
            '\- outside a class' => ['/a\-b/'],
            'octal' => ['/\012/'],
            'backreference in a class' => ['/(a)[\1]/'],
        ];
    }

    #[Test]
    #[DataProvider('pcreOnly')]
    public function a_regex_with_pcre_only_constructs_has_no_pattern(string $regex)
    {
        $this->assertSame([], RuleHints::parse(["regex:$regex"]));
    }

    #[Test]
    public function a_dollar_that_also_matches_before_a_final_newline_still_does()
    {
        $this->assertSame(1, preg_match('/^a$/', "a\n"));
        $this->assertSame(['pattern' => '^a(?=\n?$)'], RuleHints::parse(['regex:/^a$/']));
        $this->assertSame(['pattern' => '^(?!b(?=\n?$))[$]\$'], RuleHints::parse(['regex:/^(?!b$)[$]\$/']));

        $this->assertSame(0, preg_match('/^a$/D', "a\n"));
        $this->assertSame(['pattern' => '^a$'], RuleHints::parse(['regex:/^a$/D']));
        $this->assertSame(['pattern' => '^a$', 'patternFlags' => 'm'], RuleHints::parse(['regex:/^a$/mD']));
    }

    #[Test]
    public function a_dot_and_whitespace_match_the_same_characters_as_in_pcre()
    {
        $this->assertSame(1, preg_match('/^.+$/u', "a\r\u{2028}"));
        $this->assertSame(['pattern' => '^[^\n]{3,}(?=\n?$)', 'patternFlags' => 'u'], RuleHints::parse(['regex:/^.{3,}$/u']));
        $this->assertSame(['pattern' => '^.+(?=\n?$)', 'patternFlags' => 'su'], RuleHints::parse(['regex:/^.+$/su']));

        $this->assertSame(1, preg_match('/^(?![a-z]*\s)/', "a\u{a0}b"));
        $this->assertSame(['pattern' => '^(?![a-z]*[ \t-\r])[a-z \t-\r-]'], RuleHints::parse(['regex:/^(?![a-z]*\s)[a-z\s-]/']));
    }

    public static function acceptedOnlyByPcre(): array
    {
        return [
            '\w under u' => ['/^\w+$/u', 'é'],
            '\d under u' => ['/^\d+$/u', '٣'],
            '\s under u' => ['/^\s$/u', "\u{85}"],
            '\W under u' => ['/^\W$/u', "\u{2028}"],
            '\S under u' => ['/^\S$/u', "\u{feff}"],
            '\b under u' => ['/^é\b/u', 'é'],
            '\w in a class under u' => ['/^[\w-]+$/u', 'é'],
            'dot' => ['/^.{2,}$/', 'é'],
            'negated class' => ['/^[^<>]{2}$/', 'é'],
            '\D' => ['/^\D{2}$/', 'é'],
            '\W' => ['/^\W{2}$/', 'é'],
            '\S' => ['/^\S{2}$/', 'é'],
            '\D in a class' => ['/^[\D]{2}$/', 'é'],
            '\W in a class' => ['/^[\W_]{2}$/', 'é'],
            '\S in a class' => ['/^[\S]{2}$/', 'é'],
            '\B inside a character' => ['/\B/', 'aéb'],
            'non-ASCII in a class' => ['/^[éè]{2}$/', 'é'],
            'high byte' => ['/^[\x80-\xff]+$/', '日'],
            '\b under i' => ['/^s\b/i', "s\u{17f}"],
            'lookahead for a letter under i' => ['/^a(?!s)/i', "a\u{17f}"],
            'lookbehind for a letter under i' => ['/(?<!k)a/i', "\u{212a}a"],
            'lookahead for \w under i' => ['/^a(?!\w)/i', "a\u{17f}"],
            'lookahead for a range under i' => ['/^a(?![ -~])/i', "a\u{17f}"],
            'nested lookahead under i' => ['/^a(?!(?:-)?s)/i', "a\u{17f}"],
            'lookahead for $ under m' => ['/^a(?!$)/m', "a\rb"],
            'lookbehind for ^ under m' => ['/(?<!^)a/m', "\ra"],
        ];
    }

    #[Test]
    #[DataProvider('acceptedOnlyByPcre')]
    public function a_regex_that_js_reads_more_strictly_is_left_to_the_server(string $regex, string $value)
    {
        $this->assertSame(1, preg_match($regex, $value));
        $this->assertSame([], RuleHints::parse(["regex:$regex"]));
    }

    #[Test]
    public function ascii_patterns_are_kept_without_u_and_wider_ones_with_it()
    {
        $this->assertSame(['pattern' => '^[\w.-]{2,}(?=\n?$)'], RuleHints::parse(['regex:/^[\w.-]{2,}$/']));
        $this->assertSame(['pattern' => '^[^<>é]{2}(?=\n?$)', 'patternFlags' => 'u'], RuleHints::parse(['regex:/^[^<>é]{2}$/u']));
    }

    #[Test]
    public function a_negative_lookaround_js_folds_the_same_way_is_kept_under_i()
    {
        $this->assertSame(['pattern' => '^(?!-)(?![0-9]+-)[a-z0-9-]+$', 'patternFlags' => 'i'], RuleHints::parse(['regex:/^(?!-)(?![0-9]+-)[a-z0-9-]+$/iD']));
        $this->assertSame(['pattern' => '^(?!s)a', 'patternFlags' => 'iu'], RuleHints::parse(['regex:/^(?!s)a/iu']));
    }

    #[Test]
    public function js_compatible_groups_and_quantifiers_are_kept()
    {
        $regex = '^(?:a|b)(?=c)(?!d)(?<=e)(?<!f)(?<name>g)[+*?]a+?b*c{2}$';

        $this->assertSame(['pattern' => $regex], RuleHints::parse(["regex:/$regex/D"]));
    }

    public static function bracketsInAClass(): array
    {
        return [
            'leading ]' => ['/^[]a]+$/D', ']a', ['pattern' => '^[\]a]+$']],
            'leading ] under u' => ['/^[]a]+$/uD', ']a', ['pattern' => '^[\]a]+(?=$)', 'patternFlags' => 'u']],
            'leading ] after ^' => ['/^[^]a]+$/uD', 'b[', ['pattern' => '^[^\]a]+(?=$)', 'patternFlags' => 'u']],
            'leading ] before [' => ['/^[][a-z]+$/D', 'a[b]', ['pattern' => '^[\][a-z]+$']],
            'leading ] and [ after ^' => ['/^[^][]$/uD', 'a', ['pattern' => '^[^\][](?=$)', 'patternFlags' => 'u']],
            'range from a leading ]' => ['/^[]-a]+$/D', ']^_`a', ['pattern' => '^[\]-a]+$']],
            '[ at the end' => ['/^[a[]+$/D', 'a[', ['pattern' => '^[a[]+$']],
        ];
    }

    #[Test]
    #[DataProvider('bracketsInAClass')]
    public function a_bracket_in_a_class_is_a_literal_as_in_pcre(string $regex, string $value, array $hints)
    {
        $this->assertSame(1, preg_match($regex, $value));
        $this->assertSame($hints, RuleHints::parse(["regex:$regex"]));
    }

    #[Test]
    public function only_the_untranslatable_regex_is_dropped()
    {
        $this->assertSame(['pattern' => '^b'], RuleHints::parse(['regex:/^a++/', 'regex:/^b/']));
    }

    #[Test]
    public function prefixed_field_references_are_stripped()
    {
        $this->assertSame([
            ['rule' => 'with', 'fields' => ['a', 'b', 'c']],
            ['rule' => 'if', 'fields' => ['type'], 'values' => ['x']],
        ], RuleHints::requirements(['required_with:attributes.a,relationships.b,c', 'required_if:attributes.type,x'])['when']);
    }

    #[Test]
    public function a_condition_on_a_field_that_does_not_resolve_is_undescribable()
    {
        $resolves = fn (string $reference) => $reference !== 'attributes.a';

        $this->assertSame(
            ['always' => false, 'when' => [['rule' => 'with', 'fields' => ['b']]], 'undescribable' => true],
            RuleHints::requirements(['required_with:b,attributes.a', 'required_if:attributes.a,x', 'required_with:relationships.b'], $resolves)
        );
    }

    #[Test]
    public function a_null_compared_value_is_null()
    {
        $this->assertSame(
            [['rule' => 'if', 'fields' => ['type'], 'values' => [null, 'a']]],
            RuleHints::requirements(['required_if:type,null,a'])['when']
        );
    }

    #[Test]
    public function rule_when_leaves_requirements_to_the_server()
    {
        $undescribable = ['always' => false, 'when' => [], 'undescribable' => true];
        $sometimes = Rule::when(true, ['sometimes']);

        $this->assertTrue($this->validator([], ['x' => [$sometimes, 'required']])->passes());
        $this->assertSame($undescribable, RuleHints::requirements([$sometimes, 'required']));
        $this->assertSame($undescribable, RuleHints::requirements(['required_with:y', $sometimes]));
        $this->assertSame($undescribable, RuleHints::requirements([Rule::when(fn () => true, ['required'])]));
    }

    #[Test]
    public function rule_when_is_left_to_the_server_next_to_sometimes_too()
    {
        $nullable = Rule::when(true, ['nullable']);

        $this->assertTrue($this->validator(['x' => null], ['x' => ['sometimes', 'string', $nullable]])->passes());
        $this->assertTrue($this->validator(['x' => null], ['x' => ['sometimes', 'string']])->fails());

        $this->assertSame(['always' => false, 'when' => [], 'undescribable' => true], RuleHints::requirements(['sometimes', 'string', $nullable]));
        $this->assertFalse(RuleHints::requirements(['sometimes', Rule::requiredIf(fn () => true)])['undescribable']);
    }

    #[Test]
    public function size_rules_next_to_rule_when_are_left_to_the_server()
    {
        $numeric = Rule::when(true, ['numeric']);

        $this->assertTrue($this->validator(['x' => '7'], ['x' => [$numeric, 'min:3']])->passes());
        $this->assertSame([], RuleHints::parse([$numeric, 'min:3']));
        $this->assertSame([], RuleHints::parse(['integer', 'max:3', Rule::when(true, ['nullable'])], 'integer'));
    }

    public static function numericSpellings(): array
    {
        return [
            'alias' => [['int', 'min:3']],
            'capital' => [['Numeric', 'Min:3']],
            'whitespace' => [[' numeric', 'min :3']],
        ];
    }

    #[Test]
    #[DataProvider('numericSpellings')]
    public function rule_names_are_read_in_every_spelling_laravel_accepts(array $rules)
    {
        $this->assertTrue($this->validator(['x' => '7'], ['x' => $rules])->passes());
        $this->assertSame(3, RuleHints::parse($rules)['minimum'] ?? null);
    }

    #[Test]
    public function a_name_that_laravel_does_not_treat_as_required_is_not_required()
    {
        $this->assertTrue($this->validator([], ['x' => ['REQUIRED']])->passes());
        $this->assertFalse(RuleHints::requirements(['REQUIRED'])['always']);
        $this->assertTrue($this->validator([], ['x' => ['Required']])->fails());
        $this->assertTrue(RuleHints::requirements(['Required'])['always']);
        $this->assertSame([['rule' => 'if', 'fields' => ['type'], 'values' => [' A b']]], RuleHints::requirements(['requiredIf:type, A b'])['when']);
        $this->assertSame(['pattern' => '^A{1,2}$'], RuleHints::parse(['Regex:/^A{1,2}$/D']));
        $this->assertSame(['integer', 'boolean'], RuleHints::ruleNames(['int', 'bool:strict']));
    }

    #[Test]
    public function an_exclude_if_object_with_a_closure_counts_as_an_exclude_rule()
    {
        $this->assertSame(
            ['always' => false, 'when' => [], 'undescribable' => true],
            RuleHints::requirements([new ExcludeIf(fn () => true), 'required'])
        );
        $this->assertSame(
            ['always' => false, 'when' => [], 'undescribable' => false],
            RuleHints::requirements([new ExcludeIf(fn () => true), 'max:5'])
        );
    }

    #[Test]
    public function nothing_is_described_when_the_server_may_drop_the_field_or_add_rules()
    {
        $rules = ['email', 'regex:/^a/', 'in:a,b', 'filled', 'max:1'];

        foreach (['exclude_if:type,a', new ExcludeIf(true), new ExcludeIf(fn () => true), new ExcludeUnless(false), Rule::when(true, ['exclude'])] as $rule) {
            $this->assertTrue($this->validator(['x' => 'zzz', 'type' => 'a'], ['x' => [$rule, ...$rules]])->passes());
            $this->assertSame([], RuleHints::parse([...$rules, $rule]));
        }

        $this->assertSame(['maxLength' => 1], RuleHints::parse([new ExcludeIf(false), 'max:1']));
    }

    #[Test]
    public function an_exclude_if_object_with_a_boolean_is_resolved()
    {
        $this->assertTrue(RuleHints::requirements([new ExcludeIf(false), 'required'])['always']);
        $this->assertTrue(RuleHints::requirements([new ExcludeIf(true), 'required'])['undescribable']);
    }

    #[Test]
    public function js_compatible_escapes_are_kept()
    {
        $regex = '^\\d\\w\\.\\/\\(\\)[\\-\\]\\b]\\x41\\cJ\\0(a)\\1(?<n>b)\\k<n>\\bz$';

        $this->assertSame(['pattern' => $regex], RuleHints::parse(["regex:/$regex/D"]));
    }

    #[Test]
    public function unicode_property_escapes_are_kept_with_the_u_flag()
    {
        $this->assertSame(['pattern' => '^\\p{L}\\P{Lu}(?=$)', 'patternFlags' => 'u'], RuleHints::parse(['regex:/^\\p{L}\\P{Lu}$/uD']));
    }

    #[Test]
    public function anchors_are_kept_under_m_when_not_translated()
    {
        $this->assertSame(['pattern' => '^a$', 'patternFlags' => 'm'], RuleHints::parse(['regex:/^a$/m']));
        $this->assertSame(['pattern' => '^(?!b)[a-z]', 'patternFlags' => 'm'], RuleHints::parse(['regex:/^(?!b)[a-z]/m']));
    }

    #[Test]
    public function a_custom_rule_with_a_protected_condition_does_not_break_parsing()
    {
        $rule = new class implements ValidationRule {
            protected $condition = 'whatever';
            protected string $uninitialized;

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
            }
        };

        $this->assertSame(['maxLength' => 5], RuleHints::parse([$rule, 'max:5']));
        $this->assertSame(['always' => true, 'when' => [], 'undescribable' => false], RuleHints::requirements([$rule, 'required']));
    }

    #[Test]
    public function a_custom_rule_with_an_uninitialized_typed_condition_does_not_break_parsing()
    {
        $rule = new class implements ValidationRule {
            public bool $condition;

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
            }
        };

        $this->assertSame(['always' => false, 'when' => [], 'undescribable' => false], RuleHints::requirements([$rule]));
    }

    #[Test]
    public function rule_names_read_string_forms()
    {
        $this->assertSame(['required', 'max', 'in'], RuleHints::ruleNames(['required', 'max:5', Rule::in(['a', 'b']), fn () => null]));
    }

    #[Test]
    public function rules_map_to_the_constraint_keys_they_produce()
    {
        $this->assertSame(['required', 'filled'], RuleHints::constraintKeys('required'));
        $this->assertSame(['required'], RuleHints::constraintKeys('required_without'));
        $this->assertSame([], RuleHints::constraintKeys('required_array_keys'));
        $this->assertSame(['pattern'], RuleHints::constraintKeys('regex'));
        $this->assertSame(['maxLength', 'maximum', 'maxItems'], RuleHints::constraintKeys('max'));
        $this->assertSame(['exclusiveMaximum'], RuleHints::constraintKeys('lt'));
        $this->assertSame(['maximum'], RuleHints::constraintKeys('lte'));
        $this->assertSame(['integer'], RuleHints::constraintKeys('integer'));
        $this->assertSame(['format'], RuleHints::constraintKeys('email'));
        $this->assertSame(['enum', 'items'], RuleHints::constraintKeys('in'));
        $this->assertSame([], RuleHints::constraintKeys('unique'));
    }
}

enum RuleHintsColour: string
{
    case Red = 'r';
    case Green = 'g';
    case Blue = 'b';
}

enum RuleHintsSuit
{
    case Hearts;
}
