import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/admin';
import ResourceFormModal from '../../../../src/admin/components/resource/ResourceFormModal';
import RequestError from '../../../../src/common/utils/RequestError';
import EditUserModal from '../../../../src/common/components/EditUserModal';
import ModalManager from '../../../../src/common/components/ModalManager';
import { extend } from '../../../../src/common/extend';
import type User from '../../../../src/common/models/User';
import type ItemList from '../../../../src/common/utils/ItemList';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import type { Field, FieldError } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, modalAttrs, render, schemaDocument } from '../../../unit/common/resource/fixtures';
import { usersDescriptor } from '../fixtures/usersDescriptor';

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const EDIT_USER_MODAL_CORE_FIELDS = ['username', 'email', 'password', 'groups'];

function fieldKeys(items: ItemList<unknown>): string[] {
  return Object.keys(items.toObject()).filter((key) => key !== 'submit');
}

describe('ResourceFormModal', () => {
  let user: User;
  let request: jest.Mock<any>;

  beforeAll(() => {
    bootAdmin();
  });

  beforeEach(() => {
    clearDescriptorCache();

    request = jest.fn((options: any) => {
      if (options.url.includes('/resource-schemas/')) return Promise.resolve(schemaDocument(usersDescriptor(), 'users'));
      if (options.url.endsWith('/groups')) return Promise.resolve({ data: [], links: {} });

      return Promise.resolve({ data: { type: 'users', id: '2', attributes: options.body.data.attributes ?? {} } });
    });
    app.request = request as any;

    user = app.store.pushObject<User>({
      type: 'users',
      id: '2',
      attributes: {
        username: 'normal',
        displayName: 'Normal',
        email: 'normal@machine.local',
        isEmailConfirmed: true,
        canEdit: true,
        canEditCredentials: true,
        canEditGroups: true,
        canDelete: true,
      },
      relationships: { groups: { data: [] } },
    } as any)!;
  });

  afterEach(() => jest.restoreAllMocks());

  test("its writable fields match EditUserModal's core fields", async () => {
    const { modal: resource } = await render<ResourceFormModal<User>>(
      ResourceFormModal,
      modalAttrs({ definition: new ResourceDefinition<User>('users'), model: user })
    );
    const { modal: editUser } = await render<EditUserModal>(EditUserModal, modalAttrs({ user }));

    expect(fieldKeys(editUser.fields())).toEqual(EDIT_USER_MODAL_CORE_FIELDS);

    const keys = fieldKeys(resource.fields());

    expect(keys).toEqual(expect.arrayContaining(EDIT_USER_MODAL_CORE_FIELDS));
    // EditUserModal sets isEmailConfirmed through the "Activate" button inside its email item.
    expect(keys.filter((key) => !EDIT_USER_MODAL_CORE_FIELDS.includes(key))).toEqual(['isEmailConfirmed']);
  });

  test('the create form has no token or colorScheme input (ui.widget hidden) and requires the credentials', async () => {
    const { out, modal } = await render<ResourceFormModal<User>>(
      ResourceFormModal,
      modalAttrs({ definition: new ResourceDefinition<User>('users'), model: null })
    );

    const keys = fieldKeys(modal.fields());

    expect(keys).not.toContain('token');
    expect(keys).not.toContain('colorScheme');
    expect(keys).toEqual(expect.arrayContaining(['username', 'email', 'password']));
    expect(out).not.toHaveElement('.Modal-body [name=token]');
    expect(out).not.toHaveElement('.Modal-body [name=colorScheme]');

    for (const name of ['username', 'email', 'password']) {
      expect(out).toHaveElement(`.Modal-body input[name=${name}][required]`);
    }
    expect(Object.keys(modal.formState!.validate())).toEqual(expect.arrayContaining(['username', 'email', 'password']));
  });

  test('fields() is an ItemList that extend() can add to', async () => {
    const original = ResourceFormModal.prototype.fields;

    extend(ResourceFormModal.prototype, 'fields', function (items: ItemList<any>) {
      items.add('extra', m('div.Form-group.ExtraField', 'Extra'), 5);
    });

    try {
      const { out, modal } = await render<ResourceFormModal<User>>(
        ResourceFormModal,
        modalAttrs({ definition: new ResourceDefinition<User>('users'), model: user })
      );

      expect(modal.fields().has('extra')).toBe(true);
      expect(out).toHaveElement('.Modal-body .ExtraField');
      expect(out).toHaveElement('.Modal-body input[name=username]');
    } finally {
      // restoreAllMocks() does not undo extend().
      ResourceFormModal.prototype.fields = original;
    }
  });

  test('submitData() holds the changed fields only', async () => {
    const { out, modal } = await render<ResourceFormModal<User>>(
      ResourceFormModal,
      modalAttrs({ definition: new ResourceDefinition<User>('users'), model: user })
    );

    expect(modal.submitData()).toEqual({});

    // `bidi` inputs write back only with patchMithril, so set the stream.
    modal.formState!.stream('username')('renamed');
    out.redraw();

    expect(modal.submitData()).toEqual({ username: 'renamed' });

    out.trigger('form', 'submit', {} as Event);
    await flush();

    const save = request.mock.calls.map((call: any) => call[0]).find((options: any) => options.method === 'PATCH');

    expect(save.body.data.attributes).toEqual({ username: 'renamed' });
    expect(save.body.data.relationships).toBeUndefined();
  });

  test('onsaved is called with the saved model', async () => {
    const onsaved = jest.fn();
    const attrs = modalAttrs({ definition: new ResourceDefinition<User>('users'), model: user, onsaved });
    const { out, modal } = await render<ResourceFormModal<User>>(ResourceFormModal, attrs);

    modal.formState!.stream('username')('renamed');
    out.redraw();
    out.trigger('form', 'submit', {} as Event);
    await flush();
    await flush();

    expect(onsaved).toHaveBeenCalledWith(user);
    expect(user.username()).toBe('renamed');
    expect(attrs.animateHide).toHaveBeenCalled();
  });

  test("a locale-map field's validate() error shows on it, and fields hear of it through onclienterrors", async () => {
    const heard: Record<string, FieldError[]>[] = [];

    class LocalizedUsers extends ResourceDefinition<User> {
      fields() {
        const fields = super.fields();
        const username = fields.get('username') as Field<User, Record<string, string>>;

        fields.setContent('username', {
          ...username,
          value: (model) => ({ '*': model?.username() ?? '' }),
          input: (ctx) => m('div.LocaleInput', JSON.stringify(ctx.stream())),
          validate: (value, ctx) => [
            ...ctx.check(value['*']),
            ...(value.de ? ctx.check(value.de).map((message) => ({ message: `de: ${message}`, path: 'de' })) : []),
          ],
        } as Field<User, any>);
        fields.add('switcher', { label: 'Locale', input: () => null, onclienterrors: (errors) => heard.push(errors) });

        return fields;
      }
    }

    const { out, modal } = await render<ResourceFormModal<User>>(
      ResourceFormModal,
      modalAttrs({ definition: new LocalizedUsers('users'), model: user })
    );

    modal.formState!.stream('username')({ '*': 'renamed', de: 'x' });
    out.redraw();
    out.trigger('form', 'submit', {} as Event);
    await flush();
    out.redraw();

    const tooShort = `de: ${app.translator.trans('core.lib.resource.validation.min_length', { count: 3 }, true)}`;

    expect(out).toHaveElement('.ResourceForm-field--username.has-error');
    expect(out).toContainRaw(tooShort);
    expect(heard).toEqual([{ username: [{ message: tooShort, path: 'de' }] }]);
    expect(request.mock.calls.some((call: any) => call[0].method === 'PATCH')).toBe(false);
  });

  test('a 422 pointing below a field shows on that field, the rest of the pointer as path', async () => {
    const errors = [{ status: '422', detail: 'German name taken', source: { pointer: '/data/attributes/username/de' } }];

    request.mockImplementation(async (options: any) => {
      if (options.url.includes('/resource-schemas/')) return schemaDocument(usersDescriptor(), 'users');
      if (options.url.endsWith('/groups')) return { data: [], links: {} };

      const error = new RequestError(422, JSON.stringify({ errors }), options, {} as XMLHttpRequest);
      await options.errorHandler?.(error);
      throw error;
    });

    const { out, modal } = await render<ResourceFormModal<User>>(
      ResourceFormModal,
      modalAttrs({ definition: new ResourceDefinition<User>('users'), model: user })
    );

    modal.formState!.stream('username')('renamed');
    out.redraw();
    out.trigger('form', 'submit', {} as Event);
    await flush();
    await flush();
    out.redraw();

    expect(out).toHaveElement('.ResourceForm-field--username.has-error');
    expect(out).toContainRaw('German name taken');
    expect(modal.formState!.fieldErrors('username')).toEqual([expect.objectContaining({ message: 'German name taken', path: 'de' })]);
  });

  test('every opening puts the focus on the first text field, whether the fields are drawn before or after the transition ends', async () => {
    let answer!: () => void;
    const answered = new Promise<void>((resolve) => (answer = resolve));

    request.mockImplementation(async () => {
      await answered;

      return schemaDocument(descriptor([fd('isEmailConfirmed', 'boolean'), fd('username', 'string')]), 'users');
    });

    // jsdom lays nothing out, so the focus trap would find nothing visible to focus.
    jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);

    // In the document, because detached elements can't take focus.
    const root = document.body.appendChild(document.createElement('div'));
    m.mount(root, { view: () => m(ModalManager, { state: app.modal }) });

    const show = () => app.modal.show(ResourceFormModal, { definition: new ResourceDefinition<User>('users'), model: user });
    const dialog = () => root.querySelector('.ResourceFormModal');
    const username = () => root.querySelector('input[name=username]');
    const until = async (condition: () => unknown) => {
      while (!condition()) await flush();
    };

    try {
      await show();
      await until(dialog);
      dialog()!.dispatchEvent(new Event('transitionend'));
      answer();
      await until(username);
      expect(document.activeElement).toBe(username());

      app.modal.close();
      await until(() => !dialog());

      await show();
      await until(username);
      dialog()!.dispatchEvent(new Event('transitionend'));
      expect(document.activeElement).toBe(username());
    } finally {
      app.modal.close();
      await until(() => !dialog());
      m.mount(root, null);
      root.remove();
    }
  });

  describe('focus after a save that was not accepted', () => {
    class LockedWhileLoading extends ResourceFormModal<User> {
      fieldView(key: string, field: Field<User>) {
        const input = inputs[key] ?? (typeof field.input === 'object' ? { ...field.input, disabled: this.loading } : field.input);

        return super.fieldView(key, { ...field, input });
      }
    }

    let inputs: Record<string, Field<User>['input']>;
    let root: HTMLElement;
    let modal: LockedWhileLoading;

    const control = (name: string) => root.querySelector<HTMLInputElement>(`input[name=${name}]`)!;
    const submitButton = () => root.querySelector<HTMLButtonElement>('button[type=submit]')!;

    beforeEach(async () => {
      inputs = {};

      // In the document, because detached elements can't take focus.
      root = document.body.appendChild(document.createElement('div'));
      m.mount(root, {
        view: () =>
          m(
            LockedWhileLoading as any,
            modalAttrs({
              definition: new ResourceDefinition<User>('users'),
              model: user,
              oncreate: (vnode: any) => (modal = vnode.state),
            })
          ),
      });
      await flush();
      await flush();

      modal.formState!.stream('email')('renamed@machine.local');
      m.redraw.sync();
      submitButton().focus();
    });

    afterEach(() => {
      m.mount(root, null);
      root.remove();
    });

    async function submitRefused(status: number, errors: unknown[]) {
      let answer!: () => void;
      const answered = new Promise<void>((resolve) => (answer = resolve));

      request.mockImplementation(async (options: any) => {
        await answered;

        const error = new RequestError(status, JSON.stringify({ errors }), options, {} as XMLHttpRequest);
        await options.errorHandler?.(error);
        throw error;
      });

      root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
      m.redraw.sync();
      expect(control('email').disabled).toBe(true);

      answer();
      await flush();
    }

    test('a field the server refused gets the focus, although it was disabled while loading', async () => {
      await submitRefused(422, [{ detail: 'Taken', source: { pointer: '/data/attributes/email' } }]);

      expect(document.activeElement).toBe(control('email'));
      expect(control('email').disabled).toBe(false);
    });

    test('of several refused fields, the first one in the form gets the focus', async () => {
      await submitRefused(422, [
        { detail: 'Too weak', source: { pointer: '/data/attributes/password' } },
        { detail: 'Taken', source: { pointer: '/data/attributes/email' } },
      ]);

      expect(document.activeElement).toBe(control('email'));
    });

    test.each([500, 403])('a %i without field errors leaves the focus where it is and allows another submit', async (status) => {
      await submitRefused(status, []);
      m.redraw.sync();

      expect(document.activeElement).toBe(submitButton());
      expect(submitButton().disabled).toBe(false);
    });

    test("a field the client's check refused gets the focus", async () => {
      modal.formState!.stream('username')('x');

      root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
      m.redraw.sync();
      await flush();

      expect(document.activeElement).toBe(control('username'));
    });

    test('of a refused radio group, the chosen option gets the focus', async () => {
      inputs.username = ({ stream }) =>
        ['normal', 'renamed'].map((name) =>
          m('input[type=radio][name=username]', { value: name, checked: stream() === name, onchange: () => stream(name) })
        );
      modal.formState!.stream('username')('renamed');

      await submitRefused(422, [{ detail: 'Taken', source: { pointer: '/data/attributes/username' } }]);

      expect(document.activeElement).toBe(root.querySelector('input[value=renamed]'));
    });

    describe('when the first refused field has no control', () => {
      beforeEach(() => {
        inputs.username = () => m('.Swatches');
      });

      test('the next field the server refused gets the focus', async () => {
        await submitRefused(422, [
          { detail: 'Taken', source: { pointer: '/data/attributes/username' } },
          { detail: 'Taken', source: { pointer: '/data/attributes/email' } },
        ]);

        expect(document.activeElement).toBe(control('email'));
      });

      test("the next field the client's check refused gets the focus", async () => {
        modal.formState!.stream('username')('x');
        modal.formState!.stream('email')('x');

        root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
        m.redraw.sync();
        await flush();

        expect(document.activeElement).toBe(control('email'));
      });
    });
  });

  describe('with ui hints', () => {
    function hinted() {
      const descriptor = usersDescriptor();
      const field = (name: string) => descriptor.fields.find((candidate) => candidate.name === name)!;

      field('email').ui = { ...field('email').ui, help: 'Used for notifications.', group: 'Account', priority: 5 };
      field('password').ui = { ...field('password').ui, group: 'Account', markRequired: true };
      field('username').constraints = { ...field('username').constraints, messages: { required: 'Every user needs a name.' } };
      field('isEmailConfirmed').ui = { ...field('isEmailConfirmed').ui, visibleWhen: [{ rule: 'with', fields: ['email'] }] };

      return descriptor;
    }

    beforeEach(() => {
      const fallback = request.getMockImplementation()!;

      request.mockImplementation((options: any) =>
        options.url.includes('/resource-schemas/') ? Promise.resolve(schemaDocument(hinted(), 'users')) : fallback(options)
      );
    });

    test('renders help, the group fieldset after the other fields, priority and the required mark; the form is novalidate', async () => {
      const { out } = await render<ResourceFormModal<User>>(
        ResourceFormModal,
        modalAttrs({ definition: new ResourceDefinition<User>('users'), model: null })
      );
      const root = out.rootEl as HTMLElement;

      expect(root.querySelector('form')!.hasAttribute('novalidate')).toBe(true);
      expect(out).toContainRaw('Used for notifications.');
      expect(root.querySelector('fieldset.ResourceForm-group legend')!.textContent).toBe('Account');
      expect([...root.querySelectorAll('fieldset.ResourceForm-group input')].map((el) => (el as HTMLInputElement).name)).toEqual([
        'email',
        'password',
      ]);
      expect(root.querySelector('.ResourceForm-field--password')!.classList.contains('ResourceForm-field--required')).toBe(true);

      const inputs = [...root.querySelectorAll('.Modal-body input[name]')].map((el) => (el as HTMLInputElement).name);
      expect(inputs.indexOf('username')).toBeLessThan(inputs.indexOf('email'));
    });

    test('a visibleWhen field is hidden, not validated and not sent until its condition holds; custom messages show', async () => {
      const { modal } = await render<ResourceFormModal<User>>(
        ResourceFormModal,
        modalAttrs({ definition: new ResourceDefinition<User>('users'), model: user })
      );
      const state = modal.formState!;

      expect(state.visibleFields().has('isEmailConfirmed')).toBe(true);

      state.stream('email')('');
      state.stream('isEmailConfirmed')(false);

      expect(state.visibleFields().has('isEmailConfirmed')).toBe(false);
      expect(state.buildSaveData()).toEqual({ email: '' });

      const creating = await render<ResourceFormModal<User>>(
        ResourceFormModal,
        modalAttrs({ definition: new ResourceDefinition<User>('users'), model: null })
      );

      expect(creating.modal.formState!.validate().username).toEqual(['Every user needs a name.']);
    });
  });
});
