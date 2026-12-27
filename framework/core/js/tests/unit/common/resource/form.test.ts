import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import RequestError from '../../../../src/common/utils/RequestError';
import type ItemList from '../../../../src/common/utils/ItemList';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import { patchInput } from '../../../../src/common/resource/field';
import { patchField } from '../../../../src/common/resource/fieldsFromDescriptor';
import ResourceForm, { focusFirstControl, focusFirstInvalidField } from '../../../../src/common/resource/ResourceForm';
import ResourceFormState from '../../../../src/common/resource/ResourceFormState';
import type { Field, FieldDescriptor } from '../../../../src/common/resource/types';
import { PatchedDefinition, bootAdmin, descriptor, fd, flush, nextFrame, refuse, schemaDocument } from './fixtures';

class Thing extends Model {}

type Patch = (fields: ItemList<Field<Thing>>) => void;

let lastId = 100;

function stored(attributes: Record<string, unknown>, relationships: Record<string, unknown> = {}): Thing {
  return app.store.pushObject<Thing>({ type: 'things', id: String(++lastId), attributes, relationships } as any)!;
}

function serve(fields: FieldDescriptor[]): void {
  clearDescriptorCache();
  app.request = jest.fn(() => Promise.resolve(schemaDocument(descriptor(fields)))) as any;
}

function open(fields: FieldDescriptor[], model: Thing | null = null, patch?: Patch): Promise<ResourceFormState<Thing>> {
  serve(fields);

  return ResourceFormState.create(new PatchedDefinition(patch), model);
}

async function render(fields: FieldDescriptor[], model: Thing | null = null, patch?: Patch) {
  serve(fields);

  let state!: ResourceFormState<Thing>;
  const out: any = mq(ResourceForm, { definition: new PatchedDefinition(patch), model, onstate: (s: ResourceFormState<Thing>) => (state = s) });

  await flush();
  out.redraw();

  return { out, state };
}

const refusal = (key: string, detail = 'Taken') => ({ detail, source: { pointer: `/data/attributes/${key}` } });

beforeAll(() => {
  bootAdmin();
  app.store.models.things = Thing;
});

describe('ResourceFormState', () => {
  test('only changed fields are saved, containers and relationships merged', async () => {
    const translation = (key: string): Field<Thing> => ({
      label: key,
      input: { type: 'text' },
      serialize: (value) => ({ translations: { de: { [key]: value } } }),
    });
    const relation = (name: string) => fd(name, 'toOne', { relationship: { types: ['things'] } });
    const related = stored({});
    const state = await open([fd('title', 'string'), relation('category'), relation('owner')], stored({ title: 'Knife' }), (fields) => {
      fields.add('name', translation('name'));
      fields.add('url', translation('url'));
    });

    state.stream('name')('Messer');
    state.stream('url')('https://example.de');
    state.stream('category')(related);
    state.stream('owner')(related);

    expect(state.buildSaveData()).toEqual({
      translations: { de: { name: 'Messer', url: 'https://example.de' } },
      relationships: { category: related, owner: related },
    });
  });

  test('a cleared non-nullable number is sent as null; one that was empty before is no change', async () => {
    const state = await open(
      [fd('price', 'number', { nullable: false }), fd('stock', 'integer', { nullable: false })],
      stored({ price: 12, stock: null })
    );

    state.stream('price')('');
    state.stream('stock')('');

    expect(state.buildSaveData()).toEqual({ price: null });
  });

  test('shared() is one stream per key, never sent and kept across reset()', async () => {
    const state = await open([fd('title', 'string')]);

    state.shared('open', false)(true);
    expect(state.shared('open', false)()).toBe(true);
    expect(state.buildSaveData()).toEqual({});

    state.reset();
    expect(state.shared('open', false)()).toBe(true);
  });

  test('fields without an input, with a false when() or not writable in the mode get no stream', async () => {
    const fields = [fd('title', 'string'), fd('locale', 'string', { writable: { create: true } }), fd('meta', 'array'), fd('secret', 'string')];
    const patch: Patch = (items) => patchField(items, 'secret', { when: () => false });

    expect(Object.keys((await open(fields, null, patch)).streams)).toEqual(['title', 'locale']);
    expect(Object.keys((await open(fields, stored({}), patch)).streams)).toEqual(['title']);
  });

  test('a new record is created with the changed fields only, and the form adopts the stored record', async () => {
    const state = await open([fd('title', 'string'), fd('price', 'number')]);
    const request = jest.fn((options: any) => Promise.resolve({ data: { type: 'things', id: '2', attributes: options.body.data.attributes } }));
    app.request = request as any;

    state.stream('title')('New');
    const saved = await state.save();

    expect(request.mock.calls[0][0]).toMatchObject({ method: 'POST', body: { data: { type: 'things' } } });
    expect(request.mock.calls[0][0].body.data.attributes).toEqual({ title: 'New' });
    expect(saved).toBe(app.store.getById('things', '2'));
    expect(state.model).toBe(saved);
    expect(state.isCreating()).toBe(false);
    expect(state.dirtyKeys()).toEqual([]);
  });

  describe('a field saved through its own request', () => {
    const upload =
      (afterSave: Field<Thing>['afterSave']): Patch =>
      (fields) =>
        fields.add('upload', {
          label: 'Upload',
          input: () => null,
          value: () => ({}),
          serialize: () => ({}),
          isChanged: (value: any) => value.file !== undefined,
          afterSave,
        });

    test('isChanged() decides whether afterSave() runs', async () => {
      const afterSave = jest.fn(async () => {});
      const state = await open([fd('title', 'string')], stored({ title: 'Knife' }), upload(afterSave));
      app.request = jest.fn((options: any) => Promise.resolve({ data: { ...options.body.data } })) as any;

      state.stream('title')('Renamed');
      state.stream('upload')({ file: undefined });
      await state.save();
      expect(afterSave).not.toHaveBeenCalled();

      // Plain data would compare equal: null and undefined are sent alike.
      state.stream('upload')({ file: null });
      await state.save();
      expect(afterSave).toHaveBeenCalledTimes(1);
    });

    test('saving again after a failed afterSave() retries only that', async () => {
      const requests: string[] = [];
      const file = { file: 'a.png' };
      const state = await open(
        [fd('title', 'string')],
        null,
        upload((model, body, { errorHandler }) => app.request({ method: 'POST', url: `/things/${model.id()}/upload`, body, errorHandler } as any))
      );
      let refused = true;

      app.request = jest.fn(async (options: any) => {
        requests.push(options.url);

        if (options.body !== file) return { data: { type: 'things', id: '3', attributes: options.body.data.attributes } };
        if (refused) return refuse(options, 422, [refusal('upload', 'Not an image')]);
      }) as any;

      state.stream('title')('New');
      state.stream('upload')(file);

      await expect(state.save()).rejects.toBeInstanceOf(RequestError);
      expect(state.errors).toEqual({ upload: 'Not an image' });
      expect(state.isCreating()).toBe(false);
      expect(state.dirtyKeys()).toEqual(['upload']);

      refused = false;
      await state.save();
      expect(requests).toEqual(['https://example.test/api/things', '/things/3/upload', '/things/3/upload']);
      expect(state.dirtyKeys()).toEqual([]);
    });
  });

  test('a new record starts from the descriptor defaults, sent only once changed', async () => {
    const fields = [
      fd('channel', 'string', { default: 'web' }),
      fd('listed', 'boolean', { default: false }),
      fd('body', 'string', { default: 'Hello', ui: { widget: 'textarea' } }),
      fd('note', 'string', { default: 'own getter' }),
      fd('reason', 'string', { requiredWhen: { create: [{ rule: 'without', fields: ['body'] }] } }),
    ];
    const values = (state: ResourceFormState<Thing>) => ['channel', 'listed', 'body', 'note'].map((key) => state.stream(key)());
    const patch: Patch = (items) => patchField(items, 'note', { value: () => null });
    const creating = await open(fields, null, patch);

    expect(values(creating)).toEqual(['web', false, 'Hello', null]);
    expect(creating.isRequired('reason')).toBe(false);
    expect(creating.buildSaveData()).toEqual({});

    creating.stream('channel')('shop');
    expect(creating.buildSaveData()).toEqual({ channel: 'shop' });

    const prefilled = app.store.createRecord<Thing>('things', { attributes: { channel: 'app' } });
    expect(values(await open(fields, prefilled, patch))).toEqual(['app', false, 'Hello', null]);
    expect(values(await open(fields, stored({ channel: 'app' }), patch))).toEqual(['app', null, '', null]);
  });

  test.each([
    ['a 422 lands on its field instead of the global alert', 422, undefined, { title: 'Taken' }],
    ['a 403 lands on its field instead of the global alert', 403, undefined, { title: 'Taken' }],
    ['a 500 is left to the global alert', 500, false, {}],
  ])('%s', async (_case, status, handled, errors) => {
    const state = await open([fd('title', 'string')], stored({ title: 'Knife' }));
    const results: unknown[] = [];

    app.request = jest.fn((options: any) =>
      refuse({ ...options, errorHandler: (error: RequestError) => results.push(options.errorHandler(error)) }, status, [refusal('title')])
    ) as any;
    state.stream('title')('Fork');

    await expect(state.save()).rejects.toBeInstanceOf(RequestError);
    expect(results).toEqual([handled]);
    expect(state.errors).toEqual(errors);
  });

  describe('visibility', () => {
    const conditional = [
      fd('kind', 'string'),
      fd('url', 'string', { constraints: { format: 'uri' }, ui: { visibleWhen: [{ rule: 'if', fields: ['kind'], values: ['link'] }] } }),
    ];

    test('a ui.visibleWhen field shows while a condition holds; hidden, it is neither validated nor sent', async () => {
      const state = await open(conditional);

      state.stream('url')('not a url');
      state.stream('kind')('plain');
      expect(state.isVisible('url')).toBe(false);
      expect(state.validate()).toEqual({});
      expect(state.validateField('url')).toEqual([]);
      expect(state.buildSaveData()).toEqual({ kind: 'plain' });

      state.stream('kind')('link');
      expect(state.isVisible('url')).toBe(true);
      expect(Object.keys(state.validate())).toEqual(['url']);
      expect(state.buildSaveData()).toEqual({ kind: 'link', url: 'not a url' });
    });

    test('while updating, the condition reads unchanged values too', async () => {
      expect((await open(conditional, stored({ kind: 'link' }))).isVisible('url')).toBe(true);
    });

    test('a hidden field counts as absent for the others, so a chain hides together', async () => {
      const state = await open([
        fd('a', 'string'),
        fd('b', 'string', { ui: { visibleWhen: [{ rule: 'if', fields: ['a'], values: ['yes'] }] } }),
        fd('c', 'string', { ui: { visibleWhen: [{ rule: 'with', fields: ['b'] }] } }),
      ]);

      state.stream('a')('yes');
      state.stream('b')('filled');
      expect(state.liveValues()).toEqual({ a: 'yes', b: 'filled', c: null });

      state.stream('a')('no');
      expect(state.liveValues()).toEqual({ a: 'no' });
    });

    test('when() gets the live values, and none before there are streams', async () => {
      const seen: unknown[] = [];
      const state = await open([fd('a', 'string'), fd('b', 'string')], null, (fields) =>
        patchField(fields, 'b', {
          when: (_model, values) => {
            seen.push(values);

            return !values || values.a === 'show';
          },
        })
      );

      expect(seen).toEqual([undefined]);
      expect(state.isVisible('b')).toBe(false);

      state.stream('a')('show');
      expect(state.isVisible('b')).toBe(true);
      expect(seen[seen.length - 1]).toEqual({ a: 'show', b: null });
    });
  });
});

describe('ResourceForm', () => {
  test('a field is marked required as its siblings demand, or by ui.markRequired', async () => {
    const { out, state } = await render([
      fd('a', 'string', { requiredWhen: { create: [{ rule: 'without', fields: ['b'] }] } }),
      fd('b', 'string'),
      fd('c', 'string', { requiredConditional: true, ui: { markRequired: true } }),
      fd('d', 'string', { requiredConditional: true }),
    ]);
    const marked = () => ['a', 'b', 'c', 'd'].filter((name) => out.has(`input[name=${name}][required]`));

    expect(marked()).toEqual(['a', 'c']);

    await expect(state.save()).rejects.toThrow();
    expect(Object.keys(state.errors)).toEqual(['a']);

    state.stream('b')('x');
    state.validateField('b');
    out.redraw();
    expect(marked()).toEqual(['c']);
    expect(state.errors).toEqual({});
  });

  test('a field error is an alert its control points at; an unmatched one shows on its own', async () => {
    const { out, state } = await render([fd('name', 'string')]);

    expect(out).not.toHaveElement('input[name=name][aria-invalid]');

    state.errors = { name: 'Too short', '*': 'Something else' };
    out.redraw();

    const error = out.first('.ResourceForm-field--name [role=alert]');
    const control = out.first('input[name=name]');

    expect(error.textContent).toBe('Too short');
    expect(control.getAttribute('aria-invalid')).toBe('true');
    expect(control.getAttribute('aria-describedby')).toBe(error.id);
    expect(out.first('.ResourceForm-errors').textContent).toBe('Something else');
  });

  test('loading shows an indicator, a rejected descriptor the load error', async () => {
    app.request = jest.fn(() => Promise.reject({ status: 403 })) as any;
    clearDescriptorCache();

    const out = mq(ResourceForm, { definition: new PatchedDefinition() });
    expect(out).toHaveElement('.LoadingIndicator');

    await flush();
    out.redraw();

    expect(out).toHaveElement('.ResourceForm--error');
  });

  test('native attributes follow the constraints of the mode; those the definition set stay', async () => {
    const constraints = { minimum: 1, maximum: 9, multipleOf: 0.5 };
    const fields = [
      fd('title', 'string', { constraints: { minLength: 2, maxLength: 9 }, constraintsOnUpdate: {} }),
      fd('count', 'integer', { constraints: { minimum: 1, maximum: 9 }, constraintsOnUpdate: { minimum: 2 } }),
      fd('price', 'number', { constraints, constraintsOnUpdate: {} }),
    ];
    const patch: Patch = (items) => patchInput(items, 'price', { min: 5 });
    const attrs = (out: any) =>
      ['title', 'count', 'price'].map((name) =>
        ['minlength', 'maxlength', 'min', 'max', 'step'].map((attr) => out.first(`input[name=${name}]`).getAttribute(attr))
      );

    const { out } = await render(fields, null, patch);

    expect(out).toHaveElement('form[novalidate]');
    expect(attrs(out)).toEqual([
      ['2', null, null, null, null],
      [null, null, '1', '9', '1'],
      [null, null, '5', '9', '0.5'],
    ]);
    expect(attrs((await render(fields, stored({}), patch)).out)).toEqual([
      [null, null, null, null, null],
      [null, null, '2', null, '1'],
      [null, null, '5', null, 'any'],
    ]);
  });

  describe('the input of a field whose enum depends on the mode', () => {
    /** The labels of a select's options, else the type of the control. */
    const input = (out: any, name: string) => {
      const labels = out.find(`select[name=${name}] option`).map((option: any) => option.textContent.trim());

      return labels.length ? labels.filter(Boolean) : out.first(`[name=${name}]`).type;
    };

    test('follows the mode, but stays multi-line', async () => {
      const fields = [
        fd('state', 'string', { constraints: { enum: ['draft'] }, constraintsOnUpdate: { enum: ['live', 'archived'] } }),
        fd('open', 'string', { constraints: { enum: ['a'] }, constraintsOnUpdate: { format: 'email' } }),
        fd('closed', 'string', { constraints: { minLength: 1 }, constraintsOnUpdate: { enum: ['b'] } }),
        fd('body', 'string', { constraints: { maxLength: 1000 }, constraintsOnUpdate: { maxLength: 100 } }),
      ];
      const inputs = (out: any) => fields.map(({ name }) => input(out, name));

      expect(inputs((await render(fields)).out)).toEqual([['draft'], ['a'], 'text', 'textarea']);
      expect(inputs((await render(fields, stored({}))).out)).toEqual([['live', 'archived'], 'email', ['b'], 'textarea']);
    });

    test('keeps what the definition set itself', async () => {
      const enums = { constraints: { enum: ['a'] }, constraintsOnUpdate: { enum: ['b'] } };
      const fields = [
        fd('own', 'string', { ...enums, constraintsOnUpdate: {} }),
        fd('kind', 'string', enums),
        fd('body', 'string', { ...enums, constraints: {} }),
      ];
      const { out } = await render(fields, stored({}), (items) => {
        patchInput(items, 'own', { choices: [['mine', 'Mine']] });
        patchInput(items, 'kind', { placeholder: 'Pick one' });
        patchInput(items, 'body', { type: 'textarea' });
      });

      expect(fields.map(({ name }) => input(out, name))).toEqual([['Mine'], ['Pick one', 'b'], 'textarea']);
    });
  });

  test('a relation or enum can be emptied if it is conditionally required, not if it never is nullable', async () => {
    const relation = { relationship: { types: ['things'] }, nullable: false };
    const choice = { constraints: { enum: ['draft'] }, nullable: false };
    const owner = { data: { type: 'things', id: stored({ name: 'Toby' }).id() } };
    const { out, state } = await render(
      [
        fd('owner', 'toOne', { ...relation, requiredConditional: true }),
        fd('editor', 'toOne', relation),
        fd('state', 'string', { ...choice, requiredConditional: true }),
        fd('kind', 'string', choice),
      ],
      stored({ state: 'draft', kind: 'draft' }, { owner, editor: owner })
    );
    const emptiable = ['owner', 'editor', 'state', 'kind'].filter((name) => out.has(`select[name=${name}] option[value=""]:not([disabled])`));

    expect(emptiable).toEqual(['owner', 'state']);

    emptiable.forEach((name) => {
      out.setValue(`select[name=${name}]`, '');
      out.trigger(`select[name=${name}]`, 'change');
    });

    expect(state.validate()).toEqual({});
    expect(state.buildSaveData()).toEqual({ relationships: { owner: null }, state: '' });
  });

  test('ui.group renders fieldsets between the ungrouped fields and the submit button', async () => {
    const { out } = await render([
      fd('a', 'string', { ui: { group: 'Second' } }),
      fd('b', 'string', { ui: { help: 'Shown in lists.' } }),
      fd('c', 'string', { ui: { group: 'Third' } }),
      fd('d', 'string', { ui: { group: 'Second' } }),
    ]);
    const order = [...out.rootEl.querySelectorAll('legend, input, button')].map(
      (element: any) => element.name || (element.type === 'submit' ? 'submit' : element.textContent)
    );

    expect(order).toEqual(['b', 'Second', 'a', 'd', 'Third', 'c', 'submit']);
    expect(out.first('.ResourceForm-field--b').textContent).toContain('Shown in lists.');
  });
});

describe('the focus', () => {
  let root: HTMLElement;
  let state: ResourceFormState<Thing>;

  // In the document, because detached elements can't take focus.
  beforeEach(() => {
    root = document.body.appendChild(document.createElement('div'));
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  const control = (name: string) => root.querySelector<HTMLInputElement>(`input[name=${name}]`)!;

  async function mount(fields: FieldDescriptor[], attrs: Record<string, unknown> = {}, patch?: Patch) {
    serve(fields);

    const definition = new PatchedDefinition(patch);

    m.mount(root, { view: () => m(ResourceForm as any, { definition, onstate: (s: ResourceFormState<Thing>) => (state = s), ...attrs }) });
    await nextFrame();
  }

  async function submit() {
    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    await nextFrame();
  }

  test.each([
    [
      'the first control one types in, here a date',
      '<input type="file"><input type="range"><input type="search"><input readonly><select></select><input type="date" id="target">',
    ],
    ['the first control, when one types in none', '<input type="range" id="target"><input type="checkbox">'],
    ['the next control, when the first is disabled', '<fieldset disabled><input></fieldset><input type="checkbox" id="target">'],
    ['the chosen option of a radio group', '<input type="radio" name="a"><input type="radio" name="a" checked id="target">'],
    ['the first option, when only a later group has a chosen one', '<input type="radio" name="a" id="target"><input type="radio" name="b" checked>'],
    ['the first option, when the radio buttons have no name', '<input type="radio" id="target"><input type="radio" checked>'],
    [
      'another option, when the chosen one is disabled',
      '<input type="radio" name="a" id="target"><fieldset disabled><input type="radio" name="a" checked></fieldset>',
    ],
  ])('focusFirstControl() picks %s', (_case, html) => {
    root.innerHTML = html;
    focusFirstControl(root);

    expect(document.activeElement).toBe(root.querySelector('#target'));
  });

  test('focusFirstControl() leaves a control that has the focus', () => {
    root.innerHTML = '<input name="a"><input name="b">';
    control('b').focus();
    focusFirstControl(root);

    expect(document.activeElement).toBe(control('b'));
  });

  test('focusFirstInvalidField() passes over valid fields and those without a control that can take it', () => {
    root.innerHTML =
      '<div class="ResourceForm-field"><input></div>' +
      '<div class="ResourceForm-field has-error"><button></button></div>' +
      '<div class="ResourceForm-field has-error"><fieldset disabled><input></fieldset></div>' +
      '<div class="ResourceForm-field has-error"><input id="target"></div>';
    focusFirstInvalidField(root);

    expect(document.activeElement).toBe(root.querySelector('#target'));
  });

  test('a form takes it once, and only with `autofocus`', async () => {
    await mount([fd('title', 'string')]);
    expect(document.activeElement).toBe(document.body);

    m.mount(root, null);
    await mount([fd('title', 'string')], { autofocus: true });
    expect(document.activeElement).toBe(control('title'));

    control('title').blur();
    m.redraw.sync();
    expect(document.activeElement).toBe(document.body);
  });

  describe('after a refused save', () => {
    const submitButton = () => root.querySelector<HTMLButtonElement>('button[type=submit]')!;

    beforeEach(async () => {
      const text = (name: string) => fd(name, 'string', { constraints: { maxLength: 5 } });

      await mount([text('title'), text('name'), text('code')], {}, (fields) =>
        ['title', 'name', 'code'].forEach((name) => patchField(fields, name, { input: ({ form }) => m('input', { name, disabled: form.saving }) }))
      );
      state.stream('name')('Knife');
      m.redraw.sync();
      submitButton().focus();
    });

    test('goes to the first field the server refused, although it was disabled while saving', async () => {
      app.request = jest.fn(async (options: any) => {
        m.redraw.sync();
        expect(control('name').disabled).toBe(true);

        return refuse(options, 422, [refusal('code'), refusal('name')]);
      }) as any;
      await submit();

      expect(document.activeElement).toBe(control('name'));
    });

    test('stays where it is without field errors', async () => {
      app.request = jest.fn((options: any) => refuse(options, 500, [])) as any;
      await submit();

      expect(document.activeElement).toBe(submitButton());
    });

    test("goes to the first field the client's check refused", async () => {
      state.stream('name')('Too long');
      await submit();

      expect(document.activeElement).toBe(control('name'));
    });
  });

  test('leaving an empty required field shows no error before the first save, and keeps it after that', async () => {
    await mount(['title', 'name'].map((name) => fd(name, 'string', { required: { create: true } })));

    const passThrough = async (name: string) => {
      control(name).focus();
      control(name).blur();
      await nextFrame();
    };
    const errors = () => ['title', 'name'].filter((name) => root.querySelector(`.ResourceForm-field--${name} [role=alert]`));

    await passThrough('name');
    expect(errors()).toEqual([]);

    await submit();
    await passThrough('name');
    expect(errors()).toEqual(['title', 'name']);

    state.stream('name')('Knife');
    await passThrough('name');
    expect(errors()).toEqual(['title']);
  });
});
