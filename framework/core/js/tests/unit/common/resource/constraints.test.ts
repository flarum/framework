import { conditionHolds, isRequired } from '../../../../src/common/resource/constraints';
import type { RequiredCondition } from '../../../../src/common/resource/types';
import { fd } from './fixtures';

type Rule = RequiredCondition['rule'];
type Values = Array<string | null>;

describe('conditionHolds', () => {
  const holds = (rule: Rule, fields: string[], values: Record<string, unknown>, listed?: Values) =>
    conditionHolds({ rule, fields, values: listed }, values);

  test.each<[Rule, boolean, boolean, boolean]>([
    ['with', false, true, true],
    ['withAll', false, false, true],
    ['without', true, true, false],
    ['withoutAll', true, false, false],
  ])('%s, with none, one and both of two fields present', (rule, none, one, both) => {
    expect(holds(rule, ['a', 'b'], {})).toBe(none);
    expect(holds(rule, ['a', 'b'], { a: 'x' })).toBe(one);
    expect(holds(rule, ['a', 'b'], { a: false, b: 0 })).toBe(both);
  });

  test("an empty array, null and what PHP's trim() strips count as absent", () => {
    for (const value of [[], null, ' \t\n\r\v\0']) expect(holds('with', ['a'], { a: value })).toBe(false);
    for (const value of ['\u00a0', '\f']) expect(holds('with', ['a'], { a: value })).toBe(true);
  });

  test('if / unless compare as strings, a boolean as 1/0 or true/false, a null with a missing value', () => {
    const matches = (value: unknown, listed: Values) => {
      const equal = holds('if', ['a'], { a: value }, listed);
      expect(holds('unless', ['a'], { a: value }, listed)).toBe(!equal);

      return equal;
    };

    expect(matches('mod', ['admin', 'mod'])).toBe(true);
    expect(matches('member', ['admin', 'mod'])).toBe(false);
    expect(matches(2, ['2'])).toBe(true);
    expect(matches(undefined, [null])).toBe(true);
    expect(matches(undefined, ['x'])).toBe(false);

    for (const listed of ['1', 'true']) expect([matches(true, [listed]), matches(false, [listed])]).toEqual([true, false]);
    for (const listed of ['0', 'false']) expect([matches(true, [listed]), matches(false, [listed])]).toEqual([false, true]);
  });

  test('ifAccepted / ifDeclined take the string and boolean forms, in lower case', () => {
    const answers = (value: unknown) => [holds('ifAccepted', ['a'], { a: value }), holds('ifDeclined', ['a'], { a: value })];

    for (const value of ['yes', 'on', '1', 'true', 1, true]) expect(answers(value)).toEqual([true, false]);
    for (const value of ['no', 'off', '0', 'false', 0, false]) expect(answers(value)).toEqual([false, true]);
    for (const value of ['YES', 'No', undefined]) expect(answers(value)).toEqual([false, false]);
  });
});

describe('isRequired', () => {
  const required = (rule: Rule, listed: Values, value: unknown) =>
    isRequired(fd('a', 'string', { requiredWhen: { create: [{ rule, fields: ['b'], values: listed }] } }), 'create', { b: value });

  test('is true when any condition of the given mode holds', () => {
    const field = fd('a', 'string', {
      required: { create: true },
      requiredWhen: {
        update: [
          { rule: 'with', fields: ['b'] },
          { rule: 'if', fields: ['c'], values: ['x'] },
        ],
      },
    });

    expect(isRequired(field, 'create')).toBe(true);
    expect(isRequired(field, 'update', { b: 'y' })).toBe(true);
    expect(isRequired(field, 'update', { c: 'x' })).toBe(true);
    expect(isRequired(field, 'update', { c: 'z' })).toBe(false);
  });

  test('if / unless compare as Laravel: a boolean with true/false only, numbers by value', () => {
    for (const [value, listed] of [
      [true, 'true'],
      ['1.50', '1.5'],
      ['1e1', '10'],
      ['10', ' 10\f'],
    ]) {
      expect(required('if', [listed as string], value)).toBe(true);
      expect(required('unless', [listed as string], value)).toBe(false);
    }

    for (const [value, listed] of [
      [true, '1'],
      ['1.5a', '1.5'],
      ['0x10', '16'],
      ['\u00a01', '1'],
      ['9007199254740993', '9007199254740992'],
    ]) {
      expect(required('if', [listed as string], value)).toBe(false);
    }
  });

  test.each([[undefined], [null], [''], [[]]])(
    'an empty value (%j) matches a listed null for `unless`; an `if` on it is left to the server',
    (value) => {
      expect(required('unless', [null], value)).toBe(false);
      expect(required('unless', ['x'], value)).toBe(true);
      expect(required('if', [null, ''], value)).toBe(false);
    }
  );
});
