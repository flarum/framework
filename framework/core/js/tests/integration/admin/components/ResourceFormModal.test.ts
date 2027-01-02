import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/admin';
import ResourceFormModal from '../../../../src/admin/components/resource/ResourceFormModal';
import ModalManager from '../../../../src/common/components/ModalManager';
import type User from '../../../../src/common/models/User';
import patchMithril from '../../../../src/common/utils/patchMithril';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import type { Field, InputSpec } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, flush, refuse, schemaDocument } from '../../../unit/common/resource/fixtures';

async function until(condition: () => unknown) {
  while (!condition()) await flush();
}

class LockedWhileLoading extends ResourceFormModal<User> {
  fieldView(key: string, field: Field<User>) {
    return super.fieldView(key, { ...field, input: { ...(field.input as InputSpec), disabled: this.loading } });
  }
}

describe('ResourceFormModal', () => {
  const unpatched = window.m;
  const onsaved = jest.fn();
  let user: User;
  let request: jest.Mock<any>;
  let root: HTMLElement;

  const dialog = () => root.querySelector('.ResourceFormModal');
  const control = (name: string) => root.querySelector<HTMLInputElement>(`input[name=${name}]`)!;
  const submitButton = () => root.querySelector<HTMLButtonElement>('button[type=submit]')!;
  const show = () => app.modal.show(LockedWhileLoading, { definition: new ResourceDefinition<User>('users'), model: user, onsaved });
  const endTransition = () => dialog()!.dispatchEvent(new Event('transitionend'));

  function type(name: string, value: string) {
    control(name).value = value;
    control(name).dispatchEvent(new Event('input', { bubbles: true }));
    m.redraw.sync();
  }

  beforeAll(() => bootAdmin());

  beforeEach(() => {
    clearDescriptorCache();
    onsaved.mockClear();
    request = jest.fn(() =>
      Promise.resolve(
        schemaDocument(
          descriptor([
            fd('isEmailConfirmed', 'boolean'),
            fd('username', 'string', { constraints: { minLength: 3 } }),
            fd('email', 'string', { ui: { group: 'Account' } }),
          ]),
          'users'
        )
      )
    );
    app.request = request as any;
    user = app.store.pushObject<User>({ type: 'users', id: '2', attributes: { username: 'normal', email: 'normal@machine.local' } } as any)!;

    // `bidi` inputs get their value only with it.
    patchMithril(window);

    // jsdom lays nothing out, so the focus trap would find nothing visible to focus.
    jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);

    // In the document, because detached elements can't take focus.
    root = document.body.appendChild(document.createElement('div'));
    m.mount(root, { view: () => m(ModalManager, { state: app.modal }) });
  });

  afterEach(async () => {
    app.modal.close();
    await until(() => !dialog());
    m.mount(root, null);
    root.remove();
    window.m = unpatched;
    jest.restoreAllMocks();
  });

  test.each(['before', 'after'])('fields drawn %s the transition ends: the first text field gets the focus, its text selected', async (drawn) => {
    let answer!: () => void;
    const answered = new Promise<void>((resolve) => (answer = resolve));
    const respond = request.getMockImplementation()!;

    request.mockImplementation(() => answered.then(respond));
    if (drawn === 'before') answer();

    await show();
    await until(drawn === 'before' ? () => control('username') : dialog);
    endTransition();
    answer();
    await until(() => control('username'));

    expect(document.activeElement).toBe(control('username'));
    expect([control('username').selectionStart, control('username').selectionEnd]).toEqual([0, 'normal'.length]);
  });

  test('text typed before the transition ends is not selected when it ends', async () => {
    await show();
    await until(() => control('username'));
    type('username', 'typed');
    endTransition();

    expect(control('username').selectionStart).toBe('typed'.length);
  });

  describe('saving', () => {
    beforeEach(async () => {
      await show();
      await until(() => control('username'));
      endTransition();
      type('email', 'renamed@machine.local');
      submitButton().focus();
      request.mockClear();
    });

    async function submit() {
      root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
      await flush();
      await flush();
    }

    function refuseSave(status: number, errors: unknown[]) {
      request.mockImplementation(async (options: any) => {
        m.redraw.sync();
        expect(control('email').disabled).toBe(true);

        return refuse(options, status, errors);
      });
    }

    test('sends the changed fields only, hands the record to onsaved and closes', async () => {
      request.mockImplementation((options: any) => Promise.resolve({ data: { type: 'users', id: '2', attributes: options.body.data.attributes } }));
      await submit();

      expect(request.mock.calls.map(([options]: any) => [options.method, options.body.data.attributes])).toEqual([
        ['PATCH', { email: 'renamed@machine.local' }],
      ]);
      expect(onsaved).toHaveBeenCalledWith(user);
      await until(() => !dialog());
    });

    test('focuses the field the server refused and shows its error', async () => {
      refuseSave(422, [{ detail: 'Taken', source: { pointer: '/data/attributes/email' } }]);
      await submit();

      expect(document.activeElement).toBe(control('email'));
      expect(root.querySelector('.ResourceForm-field--email [role=alert]')!.textContent).toBe('Taken');
    });

    test("sends nothing and focuses the field the client's check refused", async () => {
      type('username', 'x');
      await submit();

      expect(request).not.toHaveBeenCalled();
      expect(document.activeElement).toBe(control('username'));
    });

    test('that fails without field errors leaves the focus and allows another submit', async () => {
      refuseSave(500, []);
      await submit();
      m.redraw.sync();

      expect(document.activeElement).toBe(submitButton());
      expect(submitButton().disabled).toBe(false);
    });
  });

  test('ui.group is laid out, and the browser does not validate', async () => {
    await show();
    await until(() => control('email'));

    expect(root.querySelector('form[novalidate] fieldset legend')!.textContent).toBe('Account');
    expect(root.querySelector('fieldset')!.contains(control('email'))).toBe(true);
  });
});
