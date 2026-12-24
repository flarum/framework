import { conditionHolds, constraintsFor, isRequired } from '../../../../src/common/resource/constraints';
import type { RequiredCondition } from '../../../../src/common/resource/types';
import { fd } from './fixtures';

describe('field constraints', () => {
  const holds = (rule: RequiredCondition['rule'], fields: string[], values: Record<string, unknown>, list?: string[]) =>
    conditionHolds({ rule, fields, ...(list ? { values: list } : {}) }, values);

  test('with: any listed field present; withAll: all present', () => {
    expect(holds('with', ['a', 'b'], { a: 'x' })).toBe(true);
    expect(holds('with', ['a', 'b'], {})).toBe(false);
    expect(holds('withAll', ['a', 'b'], { a: 'x' })).toBe(false);
    expect(holds('withAll', ['a', 'b'], { a: 'x', b: false })).toBe(true);
  });

  test('without: any absent; withoutAll: all absent', () => {
    expect(holds('without', ['a', 'b'], { a: 'x' })).toBe(true);
    expect(holds('without', ['a', 'b'], { a: 'x', b: 0 })).toBe(false);
    expect(holds('withoutAll', ['a', 'b'], { a: 'x' })).toBe(false);
    expect(holds('withoutAll', ['a', 'b'], {})).toBe(true);
  });

  test('an empty array, a blank string, null and a missing key count as absent', () => {
    for (const value of [[], '   ', null, undefined]) {
      expect(holds('with', ['a'], { a: value })).toBe(false);
      expect(holds('without', ['a'], { a: value })).toBe(true);
    }

    expect(holds('without', ['a'], {})).toBe(true);
  });

  test("blank is what PHP's trim() strips: NUL is, a Unicode space is not", () => {
    for (const value of ['\0', ' \t\n\r\v\0']) expect(holds('with', ['a'], { a: value })).toBe(false);
    for (const value of ['\u00a0', '\u2003\u3000', '\f']) expect(holds('with', ['a'], { a: value })).toBe(true);
  });

  test('if / unless compare as strings, a boolean as 1/0 or true/false', () => {
    expect(holds('if', ['type'], { type: 'admin' }, ['admin', 'mod'])).toBe(true);
    expect(holds('if', ['type'], { type: 'member' }, ['admin', 'mod'])).toBe(false);
    expect(holds('if', ['n'], { n: 2 }, ['2'])).toBe(true);
    expect(holds('unless', ['type'], { type: 'admin' }, ['admin'])).toBe(false);
    expect(holds('unless', ['type'], { type: 'member' }, ['admin'])).toBe(true);
    expect(holds('unless', ['type'], {}, ['admin'])).toBe(true);

    for (const listed of ['1', 'true']) {
      expect(holds('if', ['flag'], { flag: true }, [listed])).toBe(true);
      expect(holds('if', ['flag'], { flag: false }, [listed])).toBe(false);
    }

    for (const listed of ['0', 'false']) {
      expect(holds('if', ['flag'], { flag: false }, [listed])).toBe(true);
      expect(holds('if', ['flag'], { flag: true }, [listed])).toBe(false);
    }
  });

  test('a required if / unless compares as Laravel: a boolean with true/false only, numbers by value', () => {
    const required = (rule: 'if' | 'unless', value: unknown, listed: string) =>
      isRequired(fd('a', 'string', { requiredWhen: { create: [{ rule, fields: ['b'], values: [listed] }] } }), 'create', { b: value });

    expect(required('if', true, 'true')).toBe(true);
    expect(required('if', true, '1')).toBe(false);
    expect(required('unless', true, '1')).toBe(true);
    expect(required('if', false, 'false')).toBe(true);
    expect(required('if', false, '0')).toBe(false);

    for (const [value, listed] of [
      ['1.50', '1.5'],
      [1.5, '1.50'],
      ['1e1', '10'],
      ['10', ' 10'],
    ]) {
      expect(required('if', value, listed as string)).toBe(true);
      expect(required('unless', value, listed as string)).toBe(false);
    }

    expect(required('if', '1.5a', '1.5')).toBe(false);
    expect(required('if', 'Infinity', '1e999')).toBe(false);
    expect(required('if', '0x10', '16')).toBe(false);
  });

  test('a number matches by value around the whitespace PHP allows in a numeric string, no other', () => {
    const required = (value: string) =>
      isRequired(fd('a', 'string', { requiredWhen: { create: [{ rule: 'if', fields: ['b'], values: ['1'] }] } }), 'create', { b: value });

    for (const space of [' ', '\t', '\n', '\r', '\v', '\f']) expect([required(`${space}1`), required(`1${space}`)]).toEqual([true, true]);
    for (const space of ['\u00a0', '\u2003', '\ufeff']) expect([required(`${space}1`), required(`1${space}`)]).toEqual([false, false]);
  });

  test('a null in if / unless values matches a null or missing value', () => {
    const condition = (rule: 'if' | 'unless') => ({ rule, fields: ['b'], values: [null, 'x'] });

    expect(conditionHolds(condition('if'), {})).toBe(true);
    expect(conditionHolds(condition('if'), { b: null })).toBe(true);
    expect(conditionHolds(condition('if'), { b: 'x' })).toBe(true);
    expect(conditionHolds(condition('if'), { b: 'y' })).toBe(false);
    expect(conditionHolds(condition('unless'), { b: null })).toBe(false);
    expect(conditionHolds(condition('unless'), { b: 'y' })).toBe(true);
    expect(conditionHolds({ rule: 'if', fields: ['b'], values: ['x'] }, {})).toBe(false);
  });

  test('an omitted required flag is false', () => {
    expect(isRequired({ name: 'x', kind: 'string', label: 'X' }, 'update')).toBe(false);
    expect(isRequired(fd('x', 'string', { required: { create: true } }), 'create')).toBe(true);
  });

  test('a null in the values of a required `if` never makes the field required: Laravel skips a field that is not sent', () => {
    const d = (rule: 'if' | 'unless') => fd('a', 'string', { requiredWhen: { create: [{ rule, fields: ['b'], values: [null, 'x'] }] } });

    expect(isRequired(d('if'), 'create', {})).toBe(false);
    expect(isRequired(d('if'), 'create', { b: null })).toBe(false);
    expect(isRequired(d('if'), 'create', { b: 'x' })).toBe(true);
    expect(isRequired(d('unless'), 'create', {})).toBe(false);
    expect(isRequired(d('unless'), 'create', { b: 'y' })).toBe(true);
  });

  test.each([
    ['cleared field', ''],
    ['relation without records', []],
  ])('a %s, empty in the form, matches a null in the values of a required `unless`, not of an `if`', (_case, value) => {
    const required = (rule: 'if' | 'unless', listed: string | null) =>
      isRequired(fd('a', 'string', { requiredWhen: { create: [{ rule, fields: ['b'], values: [listed] }] } }), 'create', { b: value });

    expect(required('unless', null)).toBe(false);
    expect(required('unless', '')).toBe(false);
    expect(required('unless', 'x')).toBe(true);
    expect(required('if', null)).toBe(false);
  });

  test('a required `if` on a cleared field or an empty relation is left to the server, even with an empty value listed', () => {
    const descriptor = fd('a', 'string', { requiredWhen: { update: [{ rule: 'if', fields: ['b'], values: ['', 'x'] }] } });

    expect(isRequired(descriptor, 'update', { b: '' })).toBe(false);
    expect(isRequired(descriptor, 'update', { b: [] })).toBe(false);
    expect(isRequired(descriptor, 'update', { b: 'x' })).toBe(true);
  });

  test('constraintsFor() uses constraintsOnUpdate on update only', () => {
    const d = fd('a', 'string', { constraints: { minLength: 1 }, constraintsOnUpdate: { maxLength: 2 } });

    expect(constraintsFor(d, 'create')).toEqual({ minLength: 1 });
    expect(constraintsFor(d, 'update')).toEqual({ maxLength: 2 });
    expect(constraintsFor(fd('b', 'string', { constraints: { minLength: 1 } }), 'update')).toEqual({ minLength: 1 });
    expect(constraintsFor(fd('c', 'string'), 'create')).toEqual({});
  });

  test('ifAccepted / ifDeclined accept the string and boolean forms, in lower case', () => {
    for (const value of ['yes', 'on', '1', 'true', 1, true]) {
      expect(holds('ifAccepted', ['terms'], { terms: value })).toBe(true);
      expect(holds('ifDeclined', ['terms'], { terms: value })).toBe(false);
    }

    for (const value of ['no', 'off', '0', 'false', 0, false]) {
      expect(holds('ifDeclined', ['terms'], { terms: value })).toBe(true);
      expect(holds('ifAccepted', ['terms'], { terms: value })).toBe(false);
    }

    expect(holds('ifAccepted', ['terms'], { terms: 'YES' })).toBe(false);
    expect(holds('ifDeclined', ['terms'], { terms: 'No' })).toBe(false);
    expect(holds('ifAccepted', ['terms'], {})).toBe(false);
    expect(holds('ifDeclined', ['terms'], {})).toBe(false);
  });

  test('isRequired() evaluates the conditions of the given mode only', () => {
    const d = fd('a', 'string', { requiredWhen: { create: [{ rule: 'without', fields: ['b'] }] } });

    expect(isRequired(d, 'create', {})).toBe(true);
    expect(isRequired(d, 'create', { b: 'x' })).toBe(false);
    expect(isRequired(d, 'update', {})).toBe(false);
    expect(isRequired(fd('a', 'string', { required: { update: true } }), 'create', {})).toBe(false);
  });

  test('isRequired() is true when any condition holds', () => {
    const d = fd('a', 'string', {
      requiredWhen: {
        update: [
          { rule: 'with', fields: ['b'] },
          { rule: 'if', fields: ['c'], values: ['x'] },
        ],
      },
    });

    expect(isRequired(d, 'update', { c: 'x' })).toBe(true);
    expect(isRequired(d, 'update', { b: 'y' })).toBe(true);
    expect(isRequired(d, 'update', { c: 'z' })).toBe(false);
  });

  test('requiredConditional alone does not make a field required', () => {
    expect(isRequired(fd('a', 'string', { requiredConditional: true }), 'create', {})).toBe(false);
  });
});
