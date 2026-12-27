import { jest } from '@jest/globals';
import m from 'mithril';
import type Mithril from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import RequestError from '../../../../src/common/utils/RequestError';
import type ItemList from '../../../../src/common/utils/ItemList';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import { patchInput } from '../../../../src/common/resource/field';
import { patchField } from '../../../../src/common/resource/fieldsFromDescriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceForm, { focusFirstControl, focusFirstInvalidField } from '../../../../src/common/resource/ResourceForm';
import ResourceFormState from '../../../../src/common/resource/ResourceFormState';
import type { Field, ResourceDescriptor } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, requestError, schemaDocument } from './fixtures';

class Thing extends Model {}

const things = descriptor([
  fd('title', 'string', { constraints: { maxLength: 120 }, required: { create: true } }),
  fd('price', 'number'),
  fd('locale', 'string', { writable: { create: true } }),
  fd('createdAt', 'datetime'),
  fd('meta', 'array'),
  fd('secret', 'string'),
  fd('category', 'toOne', { relationship: { types: ['categories'] } }),
]);

class ThingDefinition extends ResourceDefinition<Thing> {
  constructor() {
    super('things');
  }

  fields(): ItemList<Field<Thing>> {
    const fields = super.fields();

    patchField(fields, 'secret', { when: () => false });

    fields.add('nameDe', { label: 'Name (de)', input: { type: 'text' }, serialize: (v) => ({ translations: { de: { name: v } } }) });
    fields.add('urlDe', { label: 'URL (de)', input: { type: 'url' }, serialize: (v) => ({ translations: { de: { url: v } } }) });

    return fields;
  }
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
const nextFrame = () => new Promise((resolve) => setTimeout(resolve, 50));

function serve(d: ResourceDescriptor) {
  app.request = jest.fn(() => Promise.resolve(schemaDocument(d))) as any;
}

describe('ResourceFormState', () => {
  let thing: Thing;
  let category: Model;

  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
    app.store.models.categories = Thing;
  });

  beforeEach(() => {
    clearDescriptorCache();
    serve(things);
    category = app.store.pushObject({ type: 'categories', id: '9', attributes: { name: 'Knives' } } as any)!;
    thing = app.store.pushObject<Thing>({
      type: 'things',
      id: '1',
      attributes: { title: 'Knife', price: 12, locale: 'en', createdAt: '2026-01-01T10:00:00+00:00' },
      relationships: { category: { data: null } },
    } as any)!;
  });

  test('an unchanged field is absent from the save data', async () => {
    const state = await ResourceFormState.create(new ThingDefinition(), thing);

    state.stream('title')('Big knife');

    expect(state.buildSaveData()).toEqual({ title: 'Big knife' });
  });

  test('shared() is one stream per key, never sent and kept across reset()', async () => {
    const state = await ResourceFormState.create(new ThingDefinition(), thing);
    const open = state.shared('advancedOpen', false);

    expect(state.shared('advancedOpen', true)).toBe(open);
    expect(open()).toBe(false);

    open(true);
    state.stream('title')('Big knife');

    expect(state.buildSaveData()).toEqual({ title: 'Big knife' });

    state.reset();

    expect(state.shared('advancedOpen', false)()).toBe(true);
  });

  test('changed container fields and a changed relationship deep-merge', async () => {
    const state = await ResourceFormState.create(new ThingDefinition(), thing);

    state.stream('nameDe')('Messer');
    state.stream('urlDe')('https://example.de');
    state.stream('category')(category);

    expect(state.buildSaveData()).toEqual({
      translations: { de: { name: 'Messer', url: 'https://example.de' } },
      relationships: { category },
    });
  });

  test('clearing a non-nullable number sends null for the server to reject; an untouched empty one is not sent', async () => {
    serve(descriptor([fd('price', 'number', { nullable: false }), fd('stock', 'integer', { nullable: false })]));
    app.store.pushObject({ type: 'things', id: '1', attributes: { price: 12, stock: null } } as any);

    const state = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), thing);

    state.stream('price')('');

    expect(state.buildSaveData()).toEqual({ price: null });
  });

  test('typing into an empty value and clearing it again is not a change', async () => {
    const state = await ResourceFormState.create(new ThingDefinition(), thing);

    state.stream('nameDe')('x');
    state.stream('nameDe')('');

    expect(state.buildSaveData()).toEqual({});
  });

  test('input:false, when()===false and fields not writable in this mode get no stream', async () => {
    const editing = await ResourceFormState.create(new ThingDefinition(), thing);
    const creating = await ResourceFormState.create(new ThingDefinition(), null);

    expect(Object.keys(editing.streams)).not.toContain('meta');
    expect(Object.keys(editing.streams)).not.toContain('secret');
    expect(Object.keys(editing.streams)).not.toContain('locale');
    expect(Object.keys(creating.streams)).toContain('locale');
  });

  test('a new record is created with the changed fields only, and the form adopts the stored record', async () => {
    const state = await ResourceFormState.create(new ThingDefinition(), null);
    const request = jest.fn((options: any) => Promise.resolve({ data: { type: 'things', id: '2', attributes: options.body.data.attributes } }));
    app.request = request as any;

    state.stream('title')('New');
    const saved = await state.save();

    expect((request.mock.calls[0] as any)[0]).toMatchObject({ method: 'POST', body: { data: { type: 'things', attributes: { title: 'New' } } } });
    expect(saved.attribute('title')).toBe('New');
    expect(saved).toBe(app.store.getById('things', '2'));
    expect(state.model).toBe(saved);
    expect(state.isCreating()).toBe(false);
    expect(state.dirtyKeys()).toEqual([]);
  });

  describe('a field saved through its own request', () => {
    class Pending {
      /** A file to upload, null to remove the current one, undefined to leave it. */
      constructor(public change?: string | null) {}
    }

    function uploadDefinition(afterSave: Field<Thing, Pending>['afterSave']) {
      return new (class extends ThingDefinition {
        fields() {
          const fields = super.fields();

          fields.add('upload', {
            label: 'Upload',
            input: () => null,
            value: () => new Pending(),
            serialize: () => ({}),
            isChanged: (value: Pending) => value.change !== undefined,
            afterSave,
          } as Field<Thing, Pending> as Field<Thing>);

          return fields;
        }
      })();
    }

    test('isChanged() decides whether the value is a change, in place of comparing snapshots', async () => {
      const state = await ResourceFormState.create(uploadDefinition(undefined), thing);

      state.stream('upload')(new Pending());
      expect(state.dirtyKeys()).toEqual([]);

      // A snapshot has null for undefined too, so it would show no change.
      state.stream('upload')(new Pending(null));
      expect(state.dirtyKeys()).toEqual(['upload']);
    });

    test('afterSave() runs once a new record exists, with the stored record and the value before the reset', async () => {
      const afterSave = jest.fn(async () => {});
      const state = await ResourceFormState.create(uploadDefinition(afterSave), null);
      app.request = jest.fn((options: any) =>
        Promise.resolve({ data: { type: 'things', id: '2', attributes: options.body.data.attributes } })
      ) as any;

      state.stream('title')('New');
      const pending = new Pending('a.png');
      state.stream('upload')(pending);
      const saved = await state.save();

      expect(afterSave).toHaveBeenCalledTimes(1);
      expect((afterSave.mock.calls[0] as any[])[0]).toBe(saved);
      expect((afterSave.mock.calls[0] as any[])[1]).toBe(pending);
      expect(state.dirtyKeys()).toEqual([]);
    });

    test('afterSave() is not called for an unchanged value', async () => {
      const afterSave = jest.fn(async () => {});
      const state = await ResourceFormState.create(uploadDefinition(afterSave), thing);
      app.request = jest.fn((options: any) =>
        Promise.resolve({ data: { type: 'things', id: '1', attributes: options.body.data.attributes } })
      ) as any;

      state.stream('title')('Renamed');
      await state.save();

      expect(afterSave).not.toHaveBeenCalled();
    });

    test('a failed afterSave() rejects the save, keeps the change and the created record, and maps its 422 onto the field', async () => {
      const request = jest.fn(async (options: any) => {
        if (options.url.endsWith('/upload')) {
          const error = new RequestError(
            422,
            JSON.stringify({ errors: [{ detail: 'Not an image', source: { pointer: '/data/attributes/upload' } }] }),
            options,
            {} as XMLHttpRequest
          );
          await options.errorHandler?.(error);
          throw error;
        }

        return { data: { type: 'things', id: '2', attributes: options.body?.data?.attributes ?? {} } };
      });
      const state = await ResourceFormState.create(
        uploadDefinition(
          (model, _value, { errorHandler }) => app.request({ method: 'POST', url: `/things/${model.id()}/upload`, errorHandler }) as any
        ),
        null
      );
      app.request = request as any;

      state.stream('title')('New');
      const pending = new Pending('a.png');
      state.stream('upload')(pending);

      await expect(state.save()).rejects.toBeInstanceOf(RequestError);
      expect(state.errors).toEqual({ upload: 'Not an image' });
      expect(state.isCreating()).toBe(false);
      expect(state.stream('upload')()).toBe(pending);
      expect(state.dirtyKeys()).toEqual(['upload']);

      await expect(state.save()).rejects.toBeInstanceOf(RequestError);
      expect(request.mock.calls.map((call: any) => [call[0].method, call[0].url])).toEqual([
        ['POST', 'https://example.test/api/things'],
        ['POST', '/things/2/upload'],
        ['POST', '/things/2/upload'],
      ]);
    });
  });

  test('a new record starts from the descriptor defaults, which are sent only once changed', async () => {
    serve(
      descriptor([
        fd('channel', 'string', { default: 'web' }),
        fd('rank', 'integer', { default: 10 }),
        fd('listed', 'boolean', { default: false }),
        fd('note', 'string', { default: 'own getter' }),
      ])
    );

    class Defaults extends ResourceDefinition<Thing> {
      fields(): ItemList<Field<Thing>> {
        const fields = super.fields();

        patchField(fields, 'note', { value: () => null });

        return fields;
      }
    }

    const state = await ResourceFormState.create(new Defaults('things'), null);

    expect(state.stream('channel')()).toBe('web');
    expect(state.stream('rank')()).toBe(10);
    expect(state.stream('listed')()).toBe(false);
    expect(state.stream('note')()).toBeNull();
    expect(state.buildSaveData()).toEqual({});

    state.stream('channel')('shop');

    expect(state.buildSaveData()).toEqual({ channel: 'shop' });
  });

  test('a ui.widget field starts from its default too, so a condition on it is judged with that value', async () => {
    serve(
      descriptor([
        fd('body', 'string', { default: 'Hello', ui: { widget: 'textarea' } }),
        fd('plain', 'string', { ui: { widget: 'textarea' } }),
        fd('reason', 'string', { requiredWhen: { create: [{ rule: 'without', fields: ['body'] }] } }),
      ])
    );
    const state = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), null);

    expect(state.stream('body')()).toBe('Hello');
    expect(state.isDirty('body')).toBe(false);
    expect(state.isRequired('reason')).toBe(false);
    expect(state.stream('plain')()).toBe('');

    const unsaved = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), app.store.createRecord<Thing>('things'));
    const editing = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), thing);

    expect(unsaved.stream('body')()).toBe('Hello');
    expect(editing.stream('body')()).toBe('');
  });

  test('defaults apply to new records only, and never over a value the record already has', async () => {
    serve(descriptor([fd('title', 'string', { default: 'Untitled' })]));

    const editing = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), thing);
    const prefilled = app.store.createRecord<Thing>('things', { attributes: { title: 'Draft' } });
    const creating = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), prefilled);

    expect(editing.stream('title')()).toBe('Knife');
    expect(creating.stream('title')()).toBe('Draft');
  });

  test('a 403 not-writable pointer lands on its field', async () => {
    const state = await ResourceFormState.create(new ThingDefinition(), thing);
    const body = { errors: [{ status: '403', detail: 'Field [createdAt] is not writable', source: { pointer: '/data/attributes/createdAt' } }] };

    app.request = jest.fn(async (options: any) => {
      const error = new RequestError(403, JSON.stringify(body), options, {} as XMLHttpRequest);
      await options.errorHandler?.(error);
      throw error;
    }) as any;

    state.stream('createdAt')('2026-02-02T10:00');

    await expect(state.save()).rejects.toBeInstanceOf(RequestError);
    expect(state.errors).toEqual({ createdAt: 'Field [createdAt] is not writable' });
  });

  test('every visible field with onerrors sees all resolved errors by key after mapping', async () => {
    const seen: unknown[] = [];

    class HookDefinition extends ThingDefinition {
      fields(): ItemList<Field<Thing>> {
        const fields = super.fields();
        patchField(fields, 'title', { onerrors: (errors, form) => seen.push([errors, { ...form.errors }]) });
        patchField(fields, 'secret', { onerrors: () => seen.push('hidden') });

        return fields;
      }
    }

    const state = await ResourceFormState.create(new HookDefinition(), thing);
    const errors = [
      { detail: 'Too short', source: { pointer: '/data/attributes/title' } },
      { detail: 'Bad', source: { pointer: '/data/attributes/translations/de' } },
    ];

    app.request = jest.fn(async (options: any) => {
      const error = new RequestError(422, JSON.stringify({ errors }), options, {} as XMLHttpRequest);
      await options.errorHandler?.(error);
      throw error;
    }) as any;

    state.stream('title')('xyz');
    await expect(state.save()).rejects.toBeInstanceOf(RequestError);

    expect(seen).toEqual([
      [
        {
          title: [{ message: 'Too short', pointer: '/data/attributes/title', error: errors[0] }],
          '*': [{ message: 'Bad', pointer: '/data/attributes/translations/de', error: errors[1] }],
        },
        { title: 'Too short', '*': 'Bad' },
      ],
    ]);
  });

  test('422 errors are mapped and suppress the global alert; others fall back to it', async () => {
    const state = await ResourceFormState.create(new ThingDefinition(), thing);
    const handled: unknown[] = [];

    app.request = jest.fn(async (options: any) => {
      const error = new RequestError(
        options.method === 'PATCH' && state.stream('title')() === 'bad' ? 422 : 500,
        JSON.stringify({ errors: [{ detail: 'Too short', source: { pointer: '/data/attributes/title' } }] }),
        options,
        {} as XMLHttpRequest
      );
      handled.push(await options.errorHandler?.(error));
      throw error;
    }) as any;

    state.stream('title')('bad');
    await expect(state.save()).rejects.toBeDefined();
    expect(state.errors).toEqual({ title: 'Too short' });

    state.stream('title')('fine');
    await expect(state.save()).rejects.toBeDefined();
    expect(handled).toEqual([undefined, false]);
  });
});

describe('ResourceForm', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  beforeEach(() => {
    clearDescriptorCache();
    serve(things);
  });

  test('the required hint and error follow a requiredWhen sibling on redraw', async () => {
    serve(
      descriptor([
        fd('a', 'string', { requiredWhen: { create: [{ rule: 'without', fields: ['b'] }] } }),
        fd('b', 'string'),
        fd('c', 'string', { requiredConditional: true }),
      ])
    );

    let state!: ResourceFormState<Thing>;
    const out = mq(ResourceForm, {
      definition: new ResourceDefinition<Thing>('things'),
      model: null,
      onstate: (s: ResourceFormState<Thing>) => (state = s),
    });

    await flush();
    out.redraw();

    expect(out).toHaveElementAttr('input[name=a]', 'required');
    expect(out).not.toHaveElementAttr('input[name=c]', 'required');

    await expect(state.save()).rejects.toThrow();
    out.redraw();
    expect(out).toHaveElement('.ResourceForm-field--a.has-error');
    expect(state.errors.c).toBeUndefined();

    state.stream('b')('x');
    state.validateField('b');
    out.redraw();
    expect(out).not.toHaveElementAttr('input[name=a]', 'required');
    expect(out).not.toHaveElement('.ResourceForm-field--a.has-error');

    state.stream('b')('');
    out.redraw();
    expect(out).toHaveElementAttr('input[name=a]', 'required');

    await expect(state.save()).rejects.toThrow();
    out.redraw();
    expect(out).toHaveElement('.ResourceForm-field--a.has-error');
  });

  test('a field error is an alert the invalid control points at', async () => {
    serve(
      descriptor([
        fd('name', 'string', { required: { create: true, update: true } }),
        fd('kind', 'string', { required: { create: true, update: true }, constraints: { enum: ['a', 'b'] } }),
      ])
    );

    let state!: ResourceFormState<Thing>;
    const out = mq(ResourceForm, {
      definition: new ResourceDefinition<Thing>('things'),
      model: null,
      onstate: (s: ResourceFormState<Thing>) => (state = s),
    });

    await flush();
    out.redraw();

    expect(out).not.toHaveElement('input[name=name][aria-invalid]');

    await expect(state.save()).rejects.toThrow();
    out.redraw();

    for (const [key, control] of [
      ['name', 'input'],
      ['kind', 'select'],
    ]) {
      const error = out.first(`.ResourceForm-field--${key} .ResourceForm-error`);

      expect(error.getAttribute('role')).toBe('alert');
      expect(error.id).toBe(`${state.domId}-${key}-error`);
      expect(out.first(`${control}[name=${key}]`).getAttribute('aria-invalid')).toBe('true');
      expect(out.first(`${control}[name=${key}]`).getAttribute('aria-describedby')).toBe(error.id);
    }
  });

  test('shows a loading state, then the fields with their hints', async () => {
    const out = mq(ResourceForm, { definition: new ThingDefinition(), model: null });

    expect(out).toHaveElement('.LoadingIndicator');

    await flush();
    out.redraw();

    // `maxlength` counts UTF-16 units, so it would cut off text the server accepts.
    expect(out).not.toHaveElementAttr('input[name=title]', 'maxlength');
    expect(out).toHaveElementAttr('input[name=title]', 'required');
    expect(out).toHaveElement('input[name=price][type=number]');
    expect(out).not.toHaveElement('[name=meta]');
    expect(out).not.toHaveElement('[name=secret]');
    expect(out).toHaveElement('.ResourceForm-field--category .ResourceRelationInput');
  });

  test('autofocus focuses within the rendered form, once', async () => {
    const autofocus = jest.spyOn(ResourceForm.prototype, 'autofocus').mockImplementation(() => {});

    try {
      const plain = mq(ResourceForm, { definition: new ThingDefinition(), model: null });
      const out = mq(ResourceForm, { definition: new ThingDefinition(), model: null, autofocus: true });

      await flush();
      plain.redraw();
      out.redraw();
      out.redraw();

      expect(autofocus).toHaveBeenCalledTimes(1);
      const root = autofocus.mock.calls[0][0] as Element;
      expect(root.querySelector('input[name=title]')).not.toBeNull();
    } finally {
      autofocus.mockRestore();
    }
  });

  test('focusFirstControl leaves focus alone when it is already in a control of the form', () => {
    const root = document.createElement('form');
    root.innerHTML = '<input type="hidden" name="h"><input name="a"><input name="b">';
    document.body.appendChild(root);

    try {
      (root.querySelector('[name=b]') as HTMLElement).focus();
      focusFirstControl(root);
      expect(document.activeElement?.getAttribute('name')).toBe('b');

      (document.activeElement as HTMLElement).blur();
      focusFirstControl(root);
      expect(document.activeElement?.getAttribute('name')).toBe('a');

      root.insertAdjacentHTML('afterbegin', '<select name="locale"><option>de</option></select>');
      (document.activeElement as HTMLElement).blur();
      focusFirstControl(root);
      expect(document.activeElement?.getAttribute('name')).toBe('a');
    } finally {
      root.remove();
    }
  });

  test('a form without a text field that starts with a radio group opens with the focus on the chosen option', async () => {
    class RadioForm extends ResourceForm<Thing> {
      fieldView(key: string, field: Field<Thing>) {
        const input: Field<Thing>['input'] = ({ stream }) =>
          ['small', 'large'].map((size) => m('input[type=radio][name=size]', { value: size, checked: stream() === size }));

        return super.fieldView(key, { ...field, input });
      }
    }

    serve(descriptor([fd('size', 'string', { default: 'large' })]));

    const definition = new ResourceDefinition<Thing>('things');
    // In the document, because detached elements can't take focus.
    const root = document.body.appendChild(document.createElement('div'));
    m.mount(root, { view: () => m(RadioForm as any, { definition, autofocus: true }) });

    try {
      await nextFrame();

      expect(document.activeElement).toBe(root.querySelector('input[value=large]'));
    } finally {
      m.mount(root, null);
      root.remove();
    }
  });

  test('focusFirstInvalidField enters a radio group without a chosen option at its first, not at the chosen option of a later group', () => {
    const root = document.createElement('form');
    root.innerHTML =
      '<div class="ResourceForm-field has-error">' +
      '<input type="radio" name="size" value="small"><input type="radio" name="size" value="large">' +
      '<input type="radio" name="color" value="red"><input type="radio" name="color" value="blue" checked>' +
      '</div>';
    document.body.appendChild(root);

    try {
      focusFirstInvalidField(root);
      expect(document.activeElement?.getAttribute('value')).toBe('small');
    } finally {
      root.remove();
    }
  });

  test('focusFirstControl focuses a first radio button without a name, not a chosen one without a name of a later field', () => {
    const root = document.createElement('form');
    root.innerHTML =
      '<div class="ResourceForm-field"><input type="radio" value="small"><input type="radio" value="large"></div>' +
      '<div class="ResourceForm-field"><input type="radio" value="red" checked></div>';
    document.body.appendChild(root);

    try {
      focusFirstControl(root);
      expect(document.activeElement?.getAttribute('value')).toBe('small');
    } finally {
      root.remove();
    }
  });

  describe('the control a form opens on', () => {
    let root: HTMLElement;

    beforeEach(() => {
      root = document.body.appendChild(document.createElement('div'));
    });

    afterEach(() => {
      m.mount(root, null);
      root.remove();
    });

    async function open(first: () => Mithril.Children, second: () => Mithril.Children) {
      class TwoFieldForm extends ResourceForm<Thing> {
        fieldView(key: string, field: Field<Thing>) {
          return super.fieldView(key, { ...field, input: key === 'first' ? first : second });
        }
      }

      serve(descriptor([fd('first', 'string'), fd('second', 'string')]));

      const definition = new ResourceDefinition<Thing>('things');
      m.mount(root, { view: () => m(TwoFieldForm as any, { definition, autofocus: true }) });
      await nextFrame();
    }

    test.each([
      ['file', { type: 'file' }],
      ['range', { type: 'range' }],
      ['search', { type: 'search' }],
      ['read-only text', { type: 'text', readonly: true }],
    ])('is the text field after a %s input', async (_, attrs) => {
      await open(
        () => m('input', attrs),
        () => m('input[type=text][name=second]')
      );

      expect(document.activeElement).toBe(root.querySelector('input[name=second]'));
    });

    test('is a date input, which one types in, before a select', async () => {
      await open(
        () => m('select', m('option', 'de')),
        () => m('input[type=date]')
      );

      expect(document.activeElement).toBe(root.querySelector('input'));
    });

    test('is the first one when there is nothing to type in', async () => {
      await open(
        () => m('input[type=range]'),
        () => m('input[type=checkbox]')
      );

      expect(document.activeElement).toBe(root.querySelector('input[type=range]'));
    });

    test('is the next one that can take the focus when the first cannot', async () => {
      await open(
        () => m('fieldset[disabled]', m('input[type=text]')),
        () => m('input[type=checkbox]')
      );

      expect(document.activeElement).toBe(root.querySelector('input[type=checkbox]'));
    });

    test('is another option of a radio group whose chosen one cannot take the focus', async () => {
      await open(
        () => [m('input[type=radio][name=size][value=small]'), m('fieldset[disabled]', m('input[type=radio][name=size][value=large][checked]'))],
        () => m('input[type=checkbox]')
      );

      expect(document.activeElement).toBe(root.querySelector('input[value=small]'));
    });
  });

  test('renders field errors under their field and the rest above submit', async () => {
    let state: ResourceFormState<Thing> | null = null;
    const out = mq(ResourceForm, { definition: new ThingDefinition(), onstate: (s: ResourceFormState<Thing>) => (state = s) });

    await flush();
    state!.errors = { title: 'Too short', '*': 'Something else' };
    out.redraw();

    expect(out).toContainRaw('Too short');
    expect(out).toHaveElement('.ResourceForm-field--title.has-error');
    expect(out).toHaveElement('.ResourceForm-errors');
    expect(out).toContainRaw('Something else');
  });

  test('a rejected descriptor shows the load error', async () => {
    app.request = jest.fn(() => Promise.reject({ status: 403 })) as any;

    const out = mq(ResourceForm, { definition: new ThingDefinition() });
    await flush();
    out.redraw();

    expect(out).toHaveElement('.ResourceForm--error');
    expect(out).not.toContainRaw('core.lib.resource');
  });
});

describe('ResourceForm focus after a save that was not accepted', () => {
  class LockedWhileSaving extends ResourceForm<Thing> {
    fieldView(key: string, field: Field<Thing>) {
      return super.fieldView(key, { ...field, input: inputs[key] ?? { type: 'text', disabled: this.formState!.saving } });
    }
  }

  let inputs: Record<string, Field<Thing>['input']>;
  let root: HTMLElement;
  let state: ResourceFormState<Thing>;

  const control = (name: string) => root.querySelector<HTMLInputElement>(`input[name=${name}]`)!;
  const submitButton = () => root.querySelector<HTMLButtonElement>('button[type=submit]')!;

  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  beforeEach(async () => {
    clearDescriptorCache();
    inputs = {};
    serve(
      descriptor([
        fd('title', 'string', { constraints: { maxLength: 5 } }),
        fd('name', 'string', { constraints: { maxLength: 5 } }),
        fd('code', 'string'),
      ])
    );

    // In the document, because detached elements can't take focus.
    root = document.body.appendChild(document.createElement('div'));
    mountForm();
    await flush();

    state.stream('name')('Knife');
    m.redraw.sync();
    submitButton().focus();
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  function mountForm() {
    m.mount(root, {
      view: () =>
        m(LockedWhileSaving as any, {
          definition: new ResourceDefinition<Thing>('things'),
          onstate: (formState: ResourceFormState<Thing>) => (state = formState),
        }),
    });
  }

  async function submitRefused(status: number, errors: unknown[]) {
    let answer!: () => void;
    const answered = new Promise<void>((resolve) => (answer = resolve));

    app.request = jest.fn(async (options: any) => {
      await answered;

      const error = new RequestError(status, JSON.stringify({ errors }), options, {} as XMLHttpRequest);
      await options.errorHandler?.(error);
      throw error;
    }) as any;

    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    m.redraw.sync();
    expect(control('name').disabled).toBe(true);

    answer();
    await flush();
  }

  test('a field the server refused gets the focus, although it was disabled while saving', async () => {
    await submitRefused(422, [{ detail: 'Taken', source: { pointer: '/data/attributes/name' } }]);

    expect(document.activeElement).toBe(control('name'));
    expect(control('name').disabled).toBe(false);
  });

  test('of several refused fields, the first one in the form gets the focus', async () => {
    await submitRefused(422, [
      { detail: 'Taken', source: { pointer: '/data/attributes/code' } },
      { detail: 'Taken', source: { pointer: '/data/attributes/name' } },
    ]);

    expect(document.activeElement).toBe(control('name'));
  });

  test.each([500, 403])('a %i without field errors leaves the focus where it is', async (status) => {
    await submitRefused(status, []);

    expect(document.activeElement).toBe(submitButton());
  });

  test("a field the client's check refused gets the focus", async () => {
    state.stream('name')('Too long');

    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    await flush();

    expect(document.activeElement).toBe(control('name'));
  });

  test('of a refused radio group, the chosen option gets the focus', async () => {
    inputs.title = ({ stream }) =>
      ['small', 'large'].map((size) => m('input[type=radio][name=title]', { value: size, checked: stream() === size, onchange: () => stream(size) }));
    state.stream('title')('large');

    await submitRefused(422, [{ detail: 'Sold out', source: { pointer: '/data/attributes/title' } }]);

    expect(document.activeElement).toBe(root.querySelector('input[value=large]'));
  });

  test("a radio group whose untouched choice the client's check refused keeps its error when it gets the focus", async () => {
    clearDescriptorCache();
    serve(descriptor([fd('title', 'string', { default: 'extra large', constraints: { maxLength: 5 } }), fd('name', 'string')]));
    inputs.title = ({ stream }) =>
      ['small', 'extra large'].map((size) => m('input[type=radio][name=title]', { value: size, checked: stream() === size }));
    mountForm();
    await nextFrame();

    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    await nextFrame();

    expect(document.activeElement).toBe(root.querySelector('input[value="extra large"]'));
    expect(root.querySelector('.ResourceForm-field--title [role=alert]')).not.toBeNull();
  });

  describe('with two empty required fields', () => {
    const error = (name: string) => root.querySelector(`.ResourceForm-field--${name} [role=alert]`);

    beforeEach(async () => {
      clearDescriptorCache();
      serve(descriptor(['title', 'name'].map((name) => fd(name, 'string', { required: { create: true } }))));
      mountForm();
      await nextFrame();
    });

    async function submitFrom(name: string) {
      control(name).focus();
      root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
      await nextFrame();
    }

    async function passThrough(name: string) {
      control(name).focus();
      control(name).blur();
      await nextFrame();
    }

    test('both errors stay when the focus moves from the second field to the first', async () => {
      await submitFrom('name');

      expect(document.activeElement).toBe(control('title'));
      expect(error('title')).not.toBeNull();
      expect(error('name')).not.toBeNull();
    });

    test('passing through a refused field keeps its error until the field is valid', async () => {
      await submitFrom('title');

      await passThrough('name');
      expect(error('name')).not.toBeNull();

      state.stream('name')('Knife');
      await passThrough('name');
      expect(error('name')).toBeNull();
    });

    test('passing through an empty field before any save shows no error', async () => {
      await passThrough('name');

      expect(error('name')).toBeNull();
    });
  });

  describe('when the first refused field has no control', () => {
    const bothRefused = [
      { detail: 'Taken', source: { pointer: '/data/attributes/title' } },
      { detail: 'Taken', source: { pointer: '/data/attributes/name' } },
    ];

    test('the next field the server refused gets the focus', async () => {
      inputs.title = () => m('.Swatches');

      await submitRefused(422, bothRefused);

      expect(document.activeElement).toBe(control('name'));
    });

    test('a field whose only control cannot take the focus is passed over', async () => {
      inputs.title = () => m('fieldset[disabled]', m('input'));

      await submitRefused(422, bothRefused);

      expect(document.activeElement).toBe(control('name'));
    });

    test("the next field the client's check refused gets the focus", async () => {
      inputs.title = () => m('.Swatches');
      state.stream('title')('Too long');
      state.stream('name')('Too long');

      root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
      await flush();

      expect(document.activeElement).toBe(control('name'));
    });

    test('a multiple relation picker whose options failed to load is passed over', async () => {
      inputs.title = { type: 'relation', related: 'groups', multiple: true };
      app.request = jest.fn(() => Promise.reject(requestError())) as any;
      mountForm();
      await nextFrame();
      expect(root.querySelector('.ResourceForm-field--title .ResourceRelationInput-retry')).not.toBeNull();

      await submitRefused(422, bothRefused);

      expect(document.activeElement).toBe(control('name'));
    });
  });
});

describe('ResourceFormState visibility', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  beforeEach(() => clearDescriptorCache());

  const conditional = () =>
    descriptor([
      fd('kind', 'string', { constraints: { enum: ['plain', 'link'] } }),
      fd('url', 'string', {
        required: { create: true, update: true },
        constraints: { format: 'uri' },
        ui: { visibleWhen: [{ rule: 'if', fields: ['kind'], values: ['link'] }] },
      }),
    ]);

  test('a ui.visibleWhen field shows while a condition holds; hidden, it is neither validated nor sent', async () => {
    serve(conditional());

    const state = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), null);

    expect(state.visibleFields().has('url')).toBe(false);
    expect(state.streams.url).toBeDefined();
    expect(state.validate()).toEqual({});

    state.stream('url')('not a url');
    state.stream('kind')('plain');

    expect(state.validateField('url')).toEqual([]);
    expect(state.buildSaveData()).toEqual({ kind: 'plain' });
    expect(state.values()).toEqual({ kind: 'plain' });

    state.stream('kind')('link');

    expect(state.visibleFields().has('url')).toBe(true);
    expect(Object.keys(state.validate())).toEqual(['url']);
    expect(state.buildSaveData()).toEqual({ kind: 'link', url: 'not a url' });
  });

  test('a hidden field counts as absent for the others: a visibleWhen chain A → B → C hides together', async () => {
    serve(
      descriptor([
        fd('a', 'string'),
        fd('b', 'string', { ui: { visibleWhen: [{ rule: 'if', fields: ['a'], values: ['yes'] }] } }),
        fd('c', 'string', { ui: { visibleWhen: [{ rule: 'with', fields: ['b'] }] } }),
      ])
    );

    const state = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), null);

    state.stream('a')('yes');
    state.stream('b')('filled');

    expect(Object.keys(state.visibleFields().toObject())).toEqual(['a', 'b', 'c']);
    expect(state.liveValues()).toEqual({ a: 'yes', b: 'filled', c: null });

    state.stream('a')('no');

    expect(Object.keys(state.visibleFields().toObject())).toEqual(['a']);
    expect(state.isVisible('c')).toBe(false);
    expect(state.liveValues()).toEqual({ a: 'no' });
    expect(state.buildSaveData()).toEqual({ a: 'no' });
  });

  test('while updating, a sibling recheck clears the error of a field reverted to its unchanged value', async () => {
    serve(descriptor([fd('name', 'string', { constraints: { minLength: 3 } }), fd('bio', 'string')]));

    const thing = app.store.pushObject<Thing>({ type: 'things', id: '6', attributes: { name: 'ab', bio: '' } } as any)!;
    const state = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), thing);

    state.stream('name')('x');
    state.validateField('name');
    expect(state.errors.name).toBeDefined();

    // Back to the stored value, which is not sent.
    state.stream('name')('ab');
    state.stream('bio')('hi');
    state.validateField('bio');

    expect(state.errors.name).toBeUndefined();
  });

  test('ui.visibleWhen follows unchanged values while updating', async () => {
    serve(conditional());

    const thing = app.store.pushObject<Thing>({ type: 'things', id: '5', attributes: { kind: 'link', url: 'https://a.b' } } as any)!;
    const state = await ResourceFormState.create(new ResourceDefinition<Thing>('things'), thing);

    expect(state.visibleFields().has('url')).toBe(true);
    expect(state.dirtyKeys()).toEqual([]);
  });

  test('when() gets the live values; a one-argument when() keeps working', async () => {
    serve(descriptor([fd('a', 'string'), fd('b', 'string'), fd('c', 'string')]));

    const seen: Array<Record<string, unknown> | undefined> = [];

    class Definition extends ResourceDefinition<Thing> {
      fields(): ItemList<Field<Thing>> {
        const fields = super.fields();

        patchField(fields, 'b', {
          when: (_m, values) => {
            seen.push(values);

            return !values || values.a === 'show';
          },
        });
        patchField(fields, 'c', { when: (m) => m === null });

        return fields;
      }
    }

    const state = await ResourceFormState.create(new Definition('things'), null);

    expect(Object.keys(state.streams)).toEqual(['a', 'b', 'c']);
    expect(seen[0]).toBeUndefined();
    expect(Object.keys(state.visibleFields().toObject())).toEqual(['a', 'c']);

    state.stream('a')('show');

    expect(Object.keys(state.visibleFields().toObject())).toEqual(['a', 'b', 'c']);
    expect(seen[seen.length - 1]).toEqual({ a: 'show', b: null, c: null });
  });
});

describe('ResourceForm rendering hints', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  beforeEach(() => clearDescriptorCache());

  async function renderForm(d: ResourceDescriptor, model: Thing | null = null) {
    serve(d);

    let state!: ResourceFormState<Thing>;
    const out = mq(ResourceForm, {
      definition: new ResourceDefinition<Thing>('things'),
      model,
      onstate: (s: ResourceFormState<Thing>) => (state = s),
    });

    await flush();
    out.redraw();

    return { out, state };
  }

  test('the form is novalidate; ui.help shows as the help text; ui.markRequired marks without enforcing', async () => {
    const { out, state } = await renderForm(
      descriptor([
        fd('title', 'string', { ui: { help: 'Shown in lists.' } }),
        fd('code', 'string', { requiredConditional: true, ui: { markRequired: true } }),
      ])
    );

    expect((out.rootEl as HTMLElement).querySelector('form.ResourceForm')!.hasAttribute('novalidate')).toBe(true);
    expect(out).toContainRaw('Shown in lists.');
    expect(out).toHaveElementAttr('input[name=code]', 'required');
    expect(out).toHaveElement('.ResourceForm-field--code.ResourceForm-field--required');
    expect(state.validate()).toEqual({});
  });

  test('native attributes follow the constraints of the mode', async () => {
    const d = descriptor([
      fd('title', 'string', { constraints: { minLength: 2 }, constraintsOnUpdate: { minLength: 1 } }),
      fd('count', 'integer', { constraints: { minimum: 1, maximum: 9 } }),
      fd('price', 'number', { constraints: { multipleOf: 0.5 } }),
      fd('ratio', 'number'),
    ]);

    const { out } = await renderForm(d);

    expect(out).toHaveElementAttr('input[name=title]', 'minlength', '2');
    expect(out).toHaveElementAttr('input[name=count]', 'min', '1');
    expect(out).toHaveElementAttr('input[name=count]', 'max', '9');
    expect(out).toHaveElementAttr('input[name=count]', 'step', '1');
    expect(out).toHaveElementAttr('input[name=price]', 'step', '0.5');
    expect(out).toHaveElementAttr('input[name=ratio]', 'step', 'any');
    expect(out).not.toHaveElementAttr('input[name=title]', 'required');

    clearDescriptorCache();
    const thing = app.store.pushObject<Thing>({ type: 'things', id: '7', attributes: { title: 'x' } } as any)!;
    const editing = await renderForm(d, thing);

    expect(editing.out).toHaveElementAttr('input[name=title]', 'minlength', '1');
  });

  test('a native attribute of create constraints only is not on the edit form; one the definition set is', async () => {
    class PatchedDefinition extends ResourceDefinition<Thing> {
      fields() {
        const fields = super.fields();
        patchInput(fields, 'price', { min: 5 });

        return fields;
      }
    }

    const constraints = { minimum: 1, maximum: 9, multipleOf: 0.5 };

    serve(
      descriptor([
        fd('title', 'string', { constraints: { minLength: 2 }, constraintsOnUpdate: {} }),
        fd('count', 'number', { constraints, constraintsOnUpdate: { filled: true } }),
        fd('price', 'number', { constraints, constraintsOnUpdate: {} }),
      ])
    );
    const model = app.store.pushObject<Thing>({ type: 'things', id: '13', attributes: { title: 'x', count: 0, price: 6 } } as any)!;
    const out = mq(ResourceForm, { definition: new PatchedDefinition('things'), model });
    await flush();
    out.redraw();
    const attrs = (name: string) => ['minlength', 'min', 'max', 'step'].map((attr) => out.first(`input[name=${name}]`).getAttribute(attr));

    expect(attrs('title')).toEqual([null, null, null, null]);
    expect(attrs('count')).toEqual([null, null, null, 'any']);
    expect(attrs('price')).toEqual([null, '5', null, 'any']);
  });

  test('an enum follows the mode: its choices, or the input the other constraints imply', async () => {
    const enums = (create?: string[], update?: string[]) => ({
      constraints: create ? { enum: create } : { minLength: 1 },
      constraintsOnUpdate: update ? { enum: update } : { format: 'email' },
    });
    const d = descriptor([
      fd('state', 'string', enums(['draft'], ['live', 'archived'])),
      fd('open', 'string', enums(['a'], undefined)),
      fd('long', 'string', { constraints: { enum: ['a'] }, constraintsOnUpdate: { maxLength: 5000 } }),
      fd('plain', 'string', { constraints: { enum: ['a'] }, constraintsOnUpdate: {} }),
      fd('closed', 'string', enums(undefined, ['b'])),
    ]);
    const options = (out: any, name: string) =>
      out
        .find(`select[name=${name}] option`)
        .map((option: any) => option.getAttribute('value'))
        .filter((value: string) => value);

    const { out } = await renderForm(d);

    expect(options(out, 'state')).toEqual(['draft']);
    expect(options(out, 'open')).toEqual(['a']);
    expect(out).toHaveElement('input[name=closed][type=text]');

    clearDescriptorCache();
    const editing = await renderForm(d, app.store.pushObject<Thing>({ type: 'things', id: '8', attributes: { state: 'live' } } as any)!);

    expect(options(editing.out, 'state')).toEqual(['live', 'archived']);
    expect(editing.out).toHaveElement('input[name=open][type=email]');
    expect(editing.out).toHaveElement('textarea[name=long]');
    expect(editing.out).toHaveElement('input[name=plain][type=text]');
    expect(options(editing.out, 'closed')).toEqual(['b']);
  });

  test('an input stays multi-line on update, whatever its length limit there', async () => {
    const { out } = await renderForm(
      descriptor([fd('body', 'string', { constraints: { maxLength: 1000 }, constraintsOnUpdate: { maxLength: 100 } })]),
      app.store.pushObject<Thing>({ type: 'things', id: '10', attributes: { body: 'a\nb' } } as any)!
    );

    expect(out).toHaveElement('textarea[name=body]');
  });

  describe('a field that may be nullable, which only the server decides', () => {
    const stored = () =>
      app.store.pushPayload<Thing>({
        data: {
          type: 'things',
          id: '11',
          attributes: { state: 'draft', kind: 'a', code: 'x' },
          relationships: { owner: { data: { type: 'things', id: '12' } }, editor: { data: { type: 'things', id: '12' } } },
        },
        included: [{ type: 'things', id: '12', attributes: { name: 'Toby' } }],
      } as any);
    const undecided = { nullable: false, requiredConditional: true };
    const pickable = (out: any, name: string) => out.find(`select[name=${name}] option[value=""]:not([disabled])`).length > 0;

    test('offers the empty choice for a relation and an enum; one that is never nullable does not', async () => {
      const { out } = await renderForm(
        descriptor([
          fd('owner', 'toOne', { relationship: { types: ['things'] }, ...undecided }),
          fd('editor', 'toOne', { relationship: { types: ['things'] }, nullable: false }),
          fd('state', 'string', { constraints: { enum: ['draft'] }, ...undecided }),
          fd('kind', 'string', { constraints: { enum: ['a'] }, nullable: false }),
          fd('code', 'string', { constraints: { minLength: 1 }, constraintsOnUpdate: { enum: ['x'] }, ...undecided }),
        ]),
        stored()
      );

      expect(['owner', 'editor', 'state', 'kind', 'code'].filter((name) => pickable(out, name))).toEqual(['owner', 'state', 'code']);
    });

    test('sends a cleared relation as null, a cleared string as an empty string', async () => {
      const { out, state } = await renderForm(
        descriptor([
          fd('owner', 'toOne', { relationship: { types: ['things'] }, ...undecided }),
          fd('state', 'string', { constraints: { enum: ['draft'] }, ...undecided }),
          fd('code', 'string', undecided),
        ]),
        stored()
      );

      out.setValue('select[name=owner]', '');
      out.trigger('select[name=owner]', 'change');
      out.setValue('select[name=state]', '');
      out.trigger('select[name=state]', 'change');
      state.stream('code')('');

      expect(state.validate()).toEqual({});
      expect(state.buildSaveData()).toEqual({ relationships: { owner: null }, state: '', code: '' });
    });
  });

  test("a definition's own choices stay in both modes, with its other changes to an inferred input", async () => {
    class PatchedDefinition extends ResourceDefinition<Thing> {
      fields() {
        const fields = super.fields();
        patchInput(fields, 'state', { choices: [['mine', 'Mine']] });
        patchInput(fields, 'kind', { placeholder: 'Pick one' });

        return fields;
      }
    }

    clearDescriptorCache();
    const field = (name: string) => fd(name, 'string', { constraints: { enum: ['a'] }, constraintsOnUpdate: { enum: ['b'] } });
    serve(descriptor([field('state'), field('kind')]));
    const model = app.store.pushObject<Thing>({ type: 'things', id: '9', attributes: { state: 'x', kind: null } } as any)!;
    const out = mq(ResourceForm, { definition: new PatchedDefinition('things'), model });
    await flush();
    out.redraw();
    const labels = (name: string) => out.find(`select[name=${name}] option`).map((option: any) => option.textContent.trim());

    expect(labels('state')).toEqual(['', 'Mine']);
    expect(labels('kind')).toEqual(['Pick one', 'b']);
  });

  test('an input the definition set itself stays on update, whichever mode has an enum', async () => {
    class PatchedDefinition extends ResourceDefinition<Thing> {
      fields() {
        const fields = super.fields();
        patchInput(fields, 'body', { type: 'textarea' });
        patchInput(fields, 'rank', { type: 'enum', choices: [['1', 'First']] });

        return fields;
      }
    }

    serve(
      descriptor([
        fd('body', 'string', { constraints: { minLength: 1 }, constraintsOnUpdate: { enum: ['a'] } }),
        fd('rank', 'integer', { constraints: { enum: ['1'] }, constraintsOnUpdate: { minimum: 1 } }),
      ])
    );
    const model = app.store.pushObject<Thing>({ type: 'things', id: '14', attributes: { body: 'a', rank: 1 } } as any)!;
    const out = mq(ResourceForm, { definition: new PatchedDefinition('things'), model });
    await flush();
    out.redraw();

    expect(out).toHaveElement('textarea[name=body]');
    expect(out).toHaveElement('select[name=rank] option[value="1"]');
  });

  test('ui.group renders fieldsets after the ungrouped fields, in first-appearance order', async () => {
    const { out } = await renderForm(
      descriptor([
        fd('a', 'string', { ui: { group: 'Second' } }),
        fd('b', 'string'),
        fd('c', 'string', { ui: { group: 'Third' } }),
        fd('d', 'string', { ui: { group: 'Second' } }),
        fd('e', 'string'),
      ])
    );

    const form = out.rootEl as HTMLElement;
    const order = [...form.querySelectorAll('legend, input')].map((el) => (el.tagName === 'LEGEND' ? el.textContent : (el as HTMLInputElement).name));

    expect(order).toEqual(['b', 'e', 'Second', 'a', 'd', 'Third', 'c']);
    expect(form.querySelectorAll('fieldset.ResourceForm-group')).toHaveLength(2);
    expect(form.querySelector('.ResourceForm-submit')!.compareDocumentPosition(form.querySelector('fieldset')!)).toBe(
      Node.DOCUMENT_POSITION_PRECEDING
    );
  });
});
