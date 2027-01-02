import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceFormState from '../../../../src/common/resource/ResourceFormState';
import type { FieldConstraints, FieldDescriptor } from '../../../../src/common/resource/types';
import { ValidationError, validateValue } from '../../../../src/common/resource/validation';
import { bootAdmin, descriptor, fd, schemaDocument } from './fixtures';

class Thing extends Model {}

const t = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`core.lib.resource.validation.${key}`, params, true);

beforeAll(() => {
  bootAdmin({ debug: true });
  app.store.models.things = Thing;
});

afterEach(() => jest.restoreAllMocks());

describe('validateValue', () => {
  type Kind = FieldDescriptor['kind'];

  /** The constraint, which also keys its custom message; its settings; values that pass and that fail; the message. */
  const rules: Array<[keyof FieldConstraints, Kind, FieldConstraints, unknown[], unknown[], string, Record<string, unknown>]> = [
    ['minLength', 'string', { minLength: 3 }, ['abc'], ['ab', '😀😀'], 'min_length', { count: 3 }],
    ['maxLength', 'string', { maxLength: 3 }, ['abc', '😀😀😀'], ['abcd'], 'max_length', { count: 3 }],
    ['pattern', 'string', { pattern: '^(?![0-9]*$)[a-z0-9_-]+$', patternFlags: 'i' }, ['Simon'], ['123'], 'pattern', {}],
    ['pattern', 'string', { pattern: '^\\p{L}+$' }, ['Zoë'], ['a1'], 'pattern', {}],
    ['pattern', 'string', { patterns: [{ pattern: '^[a-z]+$' }, { pattern: 'X', flags: 'iu' }] }, ['abxc'], ['abc', 'Abx'], 'pattern', {}],
    ['enum', 'string', { enum: ['1', '2'] }, ['1'], ['3', '1.0'], 'enum', {}],
    ['enum', 'number', { enum: ['1', '2'] }, [1, '1.0'], [3, '1.5'], 'enum', {}],
    ['integer', 'string', { integer: true }, ['42', ' 7 ', '+1'], ['1e3', '2.0', 'abc'], 'integer', {}],
    ['integer', 'integer', { integer: true }, [-2, '42', '1e3', '2.0'], [1.5, '1.5', 'abc'], 'integer', {}],
    ['minimum', 'integer', { minimum: 1 }, [1, '2'], [0, '0'], 'minimum', { min: 1 }],
    ['maximum', 'integer', { maximum: 9 }, [9], [10], 'maximum', { max: 9 }],
    ['exclusiveMinimum', 'number', { exclusiveMinimum: 0 }, [0.1], [0], 'exclusive_minimum', { min: 0 }],
    ['exclusiveMaximum', 'number', { exclusiveMaximum: 1 }, [0.9], [1], 'exclusive_maximum', { max: 1 }],
    ['multipleOf', 'number', { multipleOf: 0.1 }, [0.3, '0.7'], [0.35], 'multiple_of', { value: 0.1 }],
    ['accepted', 'boolean', { accepted: true }, [true, 'yes', 'on', 1, '1', 'true'], [false, 'nah'], 'accepted', {}],
    ['declined', 'boolean', { declined: true }, [false, 'no', 'off', 0, '0', 'false'], [true, 'yes'], 'declined', {}],
    ['minItems', 'array', { minItems: 2 }, [['a', 'b']], [['a']], 'min_items', { count: 2 }],
    ['maxItems', 'array', { maxItems: 2 }, [['a', 'b']], [['a', 'b', 'c']], 'max_items', { count: 2 }],
    ['items', 'array', { items: { enum: ['a', 'b'] } }, [['a', 'a']], [['a', 'x']], 'items_enum', {}],
    ['format', 'string', { format: 'email' }, ['a@b'], ['nope'], 'email', {}],
    // `new URL()` rejects an out-of-range IPv4-looking host; Laravel's rule does not.
    ['format', 'string', { format: 'uri' }, ['https://x.y', 'http://999.1.1.1/path'], ['x.y', 'http://exa mple.com'], 'url', {}],
    ['format', 'string', { format: 'uuid' }, ['123E4567-e89b-12d3-a456-426614174000'], ['123e4567-e89b-12d3-a456'], 'uuid', {}],
    [
      'format',
      'string',
      { format: 'ulid' },
      ['01ARZ3NDEKTSV4RRFFQ69G5FAV'],
      ['81ARZ3NDEKTSV4RRFFQ69G5FAV', '01ARZ3NDEKTSV4RRFFQ69G5FAU'],
      'ulid',
      {},
    ],
    ['format', 'string', { format: 'ipv4' }, ['192.168.0.255'], ['256.1.1.1', '::1'], 'ipv4', {}],
    ['format', 'string', { format: 'ipv6' }, ['2001:db8::ff00:42:8329', '::ffff:192.0.2.1'], ['2001:db8:::1', '1.2.3.4'], 'ipv6', {}],
    ['format', 'string', { format: 'ip' }, ['1.2.3.4', '::1'], ['localhost'], 'ip', {}],
    ['format', 'string', { format: 'hex-color' }, ['#abc', '#AABBCC', '#abcd', '#aabbccdd'], ['abc', '#ab', '#abcde', '#gggggg'], 'hex_color', {}],
  ];

  test.each(rules)('%s of a %s: %j', (rule, kind, constraints, valid, invalid, key, params) => {
    const check = (value: unknown, messages?: Record<string, string>) =>
      validateValue(fd('field', kind, { constraints: { ...constraints, messages } }), value, 'create');

    for (const value of [...valid, '', null, []]) expect(check(value)).toEqual([]);
    for (const value of invalid) expect(check(value)).toEqual([t(key, params)]);

    expect(t(key, params)).not.toContain('core.lib.resource');
    expect(check(invalid[0], { [rule]: 'Own message' })).toEqual(['Own message']);
  });

  test('an unknown format passes', () => {
    expect(validateValue(fd('mac', 'string', { constraints: { format: 'mac_address' } }), 'nope', 'create')).toEqual([]);
  });

  test('a pattern JS cannot compile is skipped, with one debug warning', () => {
    const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
    const field = fd('code', 'string', { constraints: { pattern: 'a++' } });

    expect(validateValue(field, 'b', 'create')).toEqual([]);
    expect(validateValue(field, 'c', 'update')).toEqual([]);
    expect(warn).toHaveBeenCalledTimes(1);
  });

  test('a required field refuses an empty value, a filled one only when the value is sent', () => {
    const required = fd('title', 'string', { required: { create: true } });
    const filled = fd('title', 'string', { constraints: { filled: true } });

    for (const value of ['', null, []]) {
      expect(validateValue(required, value, 'create')).toEqual([t('required')]);
      expect(validateValue(required, value, 'update')).toEqual([]);
      expect(validateValue(filled, value, 'update')).toEqual([t('required')]);
      expect(validateValue(filled, value, 'update', { sent: false })).toEqual([]);
    }

    const messages = { required: 'Pick a name.', filled: 'Do not clear it.' };

    expect(validateValue({ ...required, constraints: { messages } }, '', 'create')).toEqual(['Pick a name.']);
    expect(validateValue({ ...filled, constraints: { filled: true, messages } }, '', 'create')).toEqual(['Do not clear it.']);
  });

  test('constraintsOnUpdate replaces the constraints and their messages on update', () => {
    const field = fd('age', 'integer', {
      constraints: { minimum: 18, multipleOf: 2, messages: { minimum: 'Adults only.' } },
      constraintsOnUpdate: { minimum: 21 },
    });

    expect(validateValue(field, 11, 'create')).toEqual(['Adults only.', t('multiple_of', { value: 2 })]);
    expect(validateValue(field, 11, 'update')).toEqual([t('minimum', { min: 21 })]);
  });
});

describe('ResourceFormState validation', () => {
  let request: jest.Mock<any>;

  async function open(attributes: Record<string, unknown> | null = null) {
    const model = attributes && app.store.pushObject<Thing>({ type: 'things', id: '1', attributes } as any);
    const without = [{ rule: 'without' as const, fields: ['b'] }];

    clearDescriptorCache();
    request = jest.fn(() =>
      Promise.resolve(
        schemaDocument(
          descriptor([
            fd('title', 'string', { required: { create: true, update: true }, constraints: { minLength: 3 } }),
            fd('a', 'string', { requiredWhen: { create: without, update: without } }),
            fd('b', 'string'),
            fd('c', 'string', { requiredConditional: true }),
            fd('d', 'string', { constraints: { filled: true } }),
            fd('hidden', 'string', { ui: { widget: 'hidden' } }),
            fd('e', 'string', { requiredWhen: { create: [{ rule: 'without', fields: ['hidden'] }] } }),
          ])
        )
      )
    );
    app.request = request as any;

    return ResourceFormState.create(new ResourceDefinition<Thing>('things'), model);
  }

  test('save() with an invalid field sends nothing and sets the field errors', async () => {
    const state = await open();

    request.mockClear();
    Object.entries({ title: 'ab', b: 'x', e: 'x' }).forEach(([key, value]) => state.stream(key)(value));

    await expect(state.save()).rejects.toBeInstanceOf(ValidationError);
    expect(request).not.toHaveBeenCalled();
    expect(state.errors).toEqual({ title: t('min_length', { count: 3 }) });
  });

  test('while creating, every shown field is checked; what only the server can decide is not', async () => {
    const state = await open();

    expect(Object.keys(state.validate())).toEqual(['title', 'a', 'e']);

    state.stream('b')('x');
    expect(Object.keys(state.validate())).toEqual(['title', 'e']);
  });

  test('while updating, only the changed fields are checked and count for each other', async () => {
    const state = await open({ title: '', a: 'set', b: 'x', d: 'set', hidden: 'h' });

    expect(state.validate()).toEqual({});

    state.stream('a')('');
    state.stream('d')('');
    expect(state.values()).toEqual({ a: '', d: '' });
    expect(state.validate()).toEqual({ a: [t('required')], d: [t('required')] });

    state.stream('b')('z');
    expect(state.validate()).toEqual({ d: [t('required')] });
  });

  test('while updating, the error of a field set back to its stored value goes with the next recheck', async () => {
    const state = await open({ title: '' });

    state.stream('title')('ab');
    state.validateField('title');
    expect(state.errors.title).toBeDefined();

    state.stream('title')('');
    state.validateField('b');
    expect(state.errors).toEqual({});
  });
});
