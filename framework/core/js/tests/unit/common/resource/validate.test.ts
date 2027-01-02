import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import RequestError from '../../../../src/common/utils/RequestError';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import { patchField } from '../../../../src/common/resource/fieldsFromDescriptor';
import ResourceFormState from '../../../../src/common/resource/ResourceFormState';
import { ValidationError } from '../../../../src/common/resource/validation';
import type { Field, FieldValidationContext } from '../../../../src/common/resource/types';
import { PatchedDefinition, bootAdmin, descriptor, fd, refuse, schemaDocument } from './fixtures';

class Thing extends Model {}

const t = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`core.lib.resource.validation.${key}`, params, true);

const things = descriptor([
  fd('name', 'string', { required: { create: true, update: true }, constraints: { maxLength: 5 } }),
  fd('description', 'string', { constraints: { maxLength: 5 } }),
  fd('kind', 'string', { required: { create: true, update: true } }),
  fd('extra', 'string', { ui: { visibleWhen: [{ rule: 'if', fields: ['kind'], values: ['special'] }] } }),
  fd('guessed', 'string', { conditional: true }),
  fd('prefilled', 'string', { constraints: { filled: true } }),
]);

/** A form whose fields have these patches, with a valid name and kind when creating. */
async function form(patches: Record<string, Partial<Field<Thing>>>, model: Thing | null = null) {
  const definition = new PatchedDefinition<Thing>((fields) => Object.entries(patches).forEach(([key, patch]) => patchField(fields, key, patch)));
  const state = await ResourceFormState.create(definition, model);

  if (!model) {
    state.stream('name')('Fork');
    state.stream('kind')('plain');
  }

  return state;
}

beforeAll(() => {
  bootAdmin();
  app.store.models.things = Thing;
});

beforeEach(() => {
  clearDescriptorCache();
  app.request = jest.fn(() => Promise.resolve(schemaDocument(things))) as any;
});

const thing = () => app.store.pushObject<Thing>({ type: 'things', id: '1', attributes: { name: 'Knife', description: null, kind: 'plain' } } as any)!;

describe('Field.validate', () => {
  test('replaces the descriptor check', async () => {
    const state = await form({ name: { validate: (value) => (value === 'bad' ? ['custom'] : []) } });

    state.stream('name')('bad');
    expect(state.validate()).toEqual({ name: ['custom'] });

    state.stream('name')('far too long');
    expect(state.validate()).toEqual({});
  });

  test('is called for changed and unchanged fields while updating, told apart by its context', async () => {
    const seen: Record<string, FieldValidationContext<Thing, unknown>> = {};
    const validate: Field<Thing>['validate'] = (_value, context) => {
      seen[context.key] = context;

      return [];
    };
    const state = await form({ name: { validate }, description: { validate } }, thing());

    state.stream('name')('Fork');
    state.validate();

    expect(seen.name).toMatchObject({
      form: state,
      descriptor: things.fields[0],
      mode: 'update',
      initial: 'Knife',
      values: { name: 'Fork' },
      includeUnchanged: false,
      dirty: true,
    });
    expect(seen.description).toMatchObject({ includeUnchanged: false, dirty: false });
  });

  test("ctx.check() yields core's messages for any value and descriptor", async () => {
    let checked: string[][] = [];
    const state = await form({
      prefilled: {
        validate: (_value, { check }) => {
          checked = [check('x'.repeat(6), things.fields[0]), check(null, things.fields[0]), check(null), check(null, undefined, { sent: true })];

          return [];
        },
      },
    });

    state.validate();
    expect(checked).toEqual([[t('max_length', { count: 5 })], [t('required')], [], [t('required')]]);

    state.stream('prefilled')('changed');
    state.validate();
    expect(checked[2]).toEqual([t('required')]);
  });

  test('is not called for hidden and conditional fields', async () => {
    const validate = () => ['nope'];

    expect((await form({ extra: { validate }, guessed: { validate } })).validate()).toEqual({});
  });

  test('works without a descriptor', async () => {
    const definition = new PatchedDefinition<Thing>((fields) =>
      fields.add('code', { label: 'Code', input: { type: 'text' }, validate: () => ['Enter a code'] })
    );

    expect((await ResourceFormState.create(definition, thing())).validate()).toEqual({ code: ['Enter a code'] });
  });
});

describe('the errors of a refused save', () => {
  test('client-side ones reach the onclienterrors of every shown field, with their path', async () => {
    const seen: unknown[] = [];
    const errors = [{ message: 'whole' }, { message: 'German (de): too long', path: 'de' }];
    const state = await form({
      name: { validate: () => ['whole', errors[1]] },
      description: { onclienterrors: (errors, form) => seen.push(errors, { ...form.errors }) },
      extra: { onclienterrors: () => seen.push('hidden') },
    });

    await expect(state.save()).rejects.toBeInstanceOf(ValidationError);

    expect(seen).toEqual([{ name: errors }, { name: 'whole\nGerman (de): too long' }]);
    expect(state.fieldErrors('name')).toEqual(errors);
  });

  test("the server's reach only the onerrors of every shown field, unmatched ones under '*'", async () => {
    const seen: unknown[] = [];
    const state = await form({
      name: { onclienterrors: () => seen.push('client') },
      description: { onerrors: (errors, form) => seen.push(errors, { ...form.errors }) },
      extra: { onerrors: () => seen.push('hidden') },
    });
    const errors = [
      { detail: 'Too long', source: { pointer: '/data/attributes/name/de' } },
      { detail: 'Bad', source: { pointer: '/data/attributes/unknown' } },
    ];

    app.request = jest.fn((options) => refuse(options, 422, errors)) as any;
    await expect(state.save()).rejects.toBeInstanceOf(RequestError);

    const resolved = {
      name: [{ message: 'Too long', path: 'de', pointer: '/data/attributes/name/de', error: errors[0] }],
      '*': [{ message: 'Bad', pointer: '/data/attributes/unknown', error: errors[1] }],
    };

    expect(seen).toEqual([resolved, { name: 'Too long', '*': 'Bad' }]);
    expect(state.fieldErrors('name')).toEqual(resolved.name);
  });

  test('a server error is kept by validateField() until a client-side one replaces it', async () => {
    const state = await form({});

    app.request = jest.fn((options) => refuse(options, 422, [{ detail: 'Taken', source: { pointer: '/data/attributes/name' } }])) as any;
    await expect(state.save()).rejects.toBeInstanceOf(RequestError);

    state.validateField('name');
    state.validateField('kind');
    expect(state.errors).toEqual({ name: 'Taken' });

    state.stream('name')('far too long');
    state.validateField('name');
    expect(state.fieldErrors('name')).toEqual([{ message: t('max_length', { count: 5 }) }]);

    state.stream('name')('Fork');
    state.validateField('name');
    expect(state.errors).toEqual({});
    expect(state.fieldErrors('name')).toEqual([]);
  });
});
