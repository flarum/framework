import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/forum';
import AlertManager from '../../../../src/common/components/AlertManager';
import EditUserModal from '../../../../src/common/components/EditUserModal';
import FormModal from '../../../../src/common/components/FormModal';
import ModalManager from '../../../../src/common/components/ModalManager';
import UserSelectionModal from '../../../../src/common/components/UserSelectionModal';
import type User from '../../../../src/common/models/User';
import RequestError from '../../../../src/common/utils/RequestError';
import ChangeEmailModal from '../../../../src/forum/components/ChangeEmailModal';
import ChangePasswordModal from '../../../../src/forum/components/ChangePasswordModal';
import ForgotPasswordModal from '../../../../src/forum/components/ForgotPasswordModal';
import LogInModal from '../../../../src/forum/components/LogInModal';
import NewAccessTokenModal from '../../../../src/forum/components/NewAccessTokenModal';
import RenameDiscussionModal from '../../../../src/forum/components/RenameDiscussionModal';
import SignUpModal from '../../../../src/forum/components/SignUpModal';

beforeAll(() => bootstrapForum());

describe('Form modals that send a request', () => {
  let root: HTMLElement;
  let request: jest.SpiedFunction<typeof m.request>;
  let resolveRequest: (payload: unknown) => void;
  let rejectRequest: (reason: unknown) => void;

  beforeAll(() => {
    app.boot();
    app.translator.addTranslations({
      'core.forum.change_email.incorrect_password_message': 'The password you entered is incorrect.',
      'core.forum.change_email.too_many_requests_message': 'Please wait a few minutes.',
    });
  });

  beforeEach(() => {
    // Saving a model changes it before the request is answered.
    app.store.pushPayload({
      data: [
        { type: 'users', id: '1', attributes: { username: 'ada', email: 'ada@machine.local', canEdit: true, canEditCredentials: true } },
        { type: 'discussions', id: '1', attributes: { title: 'Old title' } },
      ],
    } as any);
    app.session.user = user();

    root = document.body.appendChild(document.createElement('div'));
    m.mount(root, { view: () => [m(ModalManager, { state: app.modal }), m(AlertManager, { state: app.alerts })] });
    request = jest
      .spyOn(m, 'request')
      .mockReturnValue(new Promise((resolve, reject) => ([resolveRequest, rejectRequest] = [resolve, reject])) as any) as any;
  });

  afterEach(() => {
    app.modal.close();
    app.alerts.clear();
    m.mount(root, null);
    root.remove();
    jest.restoreAllMocks();
  });

  function user() {
    return app.store.getById<User>('users', '1')!;
  }

  function show(component: any, attrs: Record<string, unknown> = {}, stacked = false): any {
    let modal: any;

    app.modal.show(component, { ...attrs, oncreate: (vnode: any) => (modal = vnode.state) }, stacked);
    m.redraw.sync();

    return modal;
  }

  function submit(): Event {
    const event = new Event('submit', { cancelable: true });
    root.querySelector('.Modal:not(.out) form')!.dispatchEvent(event);

    return event;
  }

  function refusal(status = 422, detail = 'It was refused.') {
    return new RequestError(status, JSON.stringify({ errors: [{ detail }] }), {} as any, {} as XMLHttpRequest);
  }

  async function settle() {
    await new Promise((resolve) => setTimeout(resolve, 0));
    m.redraw.sync();
  }

  const pageAlerts = () => root.querySelector('.AlertManager')!.textContent;

  describe('EditUserModal, for a user who came without their groups', () => {
    let id = 50;

    function open() {
      const edited = app.store.pushPayload<User>({
        data: { type: 'users', id: String(++id), attributes: { username: 'bob', canEditCredentials: true } },
      } as any);

      return { edited, modal: show(EditUserModal, { user: edited }) };
    }

    function respond(edited: User) {
      resolveRequest({ data: { type: 'users', id: edited.id(), attributes: {}, relationships: { groups: { data: [] } } } });

      return settle();
    }

    it('closes and shows the error on the page when they cannot be loaded', async () => {
      const { modal } = open();
      const hide = jest.spyOn(modal, 'hide');

      rejectRequest(refusal(500));
      await settle();

      expect(hide).toHaveBeenCalledTimes(1);
      expect(root.querySelector('.Modal input')).toBeNull();
      expect(pageAlerts()).not.toBe('');
    });

    it('stays closed when they arrive after it was closed', async () => {
      const { edited, modal } = open();
      const onready = jest.spyOn(modal, 'onready');

      app.modal.close();
      m.redraw.sync();
      await respond(edited);

      expect(root.querySelector('.Modal')).toBeNull();
      expect(onready).not.toHaveBeenCalled();
    });

    it('focuses the first field once loaded, but not before the dialog is shown', async () => {
      const early = open();
      const onready = jest.spyOn(early.modal, 'onready');

      await respond(early.edited);
      expect(onready).not.toHaveBeenCalled();

      app.modal.close();
      m.redraw.sync();

      request.mockReturnValue(new Promise((resolve) => (resolveRequest = resolve)) as any);
      const { edited, modal } = open();

      modal.onready();
      await respond(edited);

      expect(document.activeElement).toBe(root.querySelector('input[name=username]'));
    });
  });
  const clickClose = () => root.querySelector<HTMLElement>('.Modal:not(.out) .Modal-close button')!.click();

  const changeEmail = (modal: any) => modal.email('grace@machine.local');

  const modals: [string, any, () => Record<string, unknown>, (modal: any) => void][] = [
    ['ChangeEmailModal', ChangeEmailModal, () => ({}), changeEmail],
    ['ChangePasswordModal', ChangePasswordModal, () => ({}), () => {}],
    ['EditUserModal', EditUserModal, () => ({ user: user() }), () => {}],
    ['ForgotPasswordModal', ForgotPasswordModal, () => ({}), () => {}],
    ['LogInModal', LogInModal, () => ({}), () => {}],
    ['NewAccessTokenModal', NewAccessTokenModal, () => ({}), () => {}],
    [
      'RenameDiscussionModal',
      RenameDiscussionModal,
      () => ({ discussion: app.store.getById('discussions', '1'), currentTitle: 'Old title' }),
      (modal) => modal.newTitle('New title'),
    ],
    ['SignUpModal', SignUpModal, () => ({}), () => {}],
  ];

  describe.each(modals)('%s', (_name, component, attrs, fill) => {
    test('sends one request when it is submitted twice before a redraw', () => {
      fill(show(component, attrs()));

      submit();
      const second = submit();

      expect(request).toHaveBeenCalledTimes(1);
      expect(second.defaultPrevented).toBe(true);
      expect(root.querySelector('.Modal:not(.out)')).not.toBeNull();
    });

    test('sends one request when its loading button is clicked, and keeps the focus', () => {
      fill(show(component, attrs()));
      const button = root.querySelector<HTMLButtonElement>('button[type=submit]')!;

      button.focus();
      button.click();
      m.redraw.sync();
      button.click();

      expect(request).toHaveBeenCalledTimes(1);
      expect(document.activeElement).toBe(button);
    });

    test('can be submitted again after a refusal', async () => {
      fill(show(component, attrs()));
      submit();
      rejectRequest(refusal());
      await settle();

      submit();

      expect(request).toHaveBeenCalledTimes(2);
    });
  });

  const dismissals: [string, () => void][] = [
    ['is fading out', clickClose],
    ['was closed and redrawn', () => (app.modal.close(), m.redraw.sync())],
    ['was closed but not redrawn', () => app.modal.close()],
    ['was replaced by another modal', () => show(ForgotPasswordModal)],
  ];

  describe.each(dismissals)('when the modal %s', (_state, dismiss) => {
    test('a refusal is shown as a page alert', async () => {
      changeEmail(show(ChangeEmailModal));
      submit();
      dismiss();
      rejectRequest(refusal());
      await settle();

      expect(pageAlerts()).toContain('It was refused.');
    });

    test("a refusal keeps the modal's own wording", async () => {
      changeEmail(show(ChangeEmailModal));
      submit();
      dismiss();
      rejectRequest(refusal(401));
      await settle();

      expect(pageAlerts()).toContain('The password you entered is incorrect.');
    });
  });

  test('a refusal is shown in the modal, and only there, while it is open', async () => {
    changeEmail(show(ChangeEmailModal));
    submit();
    rejectRequest(refusal());
    await settle();

    expect(root.querySelector('.Modal-alert')!.textContent).toContain('It was refused.');
    expect(pageAlerts()).toBe('');
  });

  test('changing the email says to wait after too many attempts', async () => {
    changeEmail(show(ChangeEmailModal));
    submit();
    rejectRequest(refusal(429));
    await settle();

    expect(root.querySelector('.Modal-alert')!.textContent).toContain('Please wait a few minutes.');
  });

  test('a refusal is shown in the modal when another one is stacked on top', async () => {
    changeEmail(show(ChangeEmailModal));
    submit();
    show(ForgotPasswordModal, {}, true);
    rejectRequest(refusal());
    await settle();

    expect(root.querySelector('.ChangeEmailModal .Modal-alert')!.textContent).toContain('It was refused.');
    expect(pageAlerts()).toBe('');
  });

  test.each([
    ['ChangePasswordModal', ChangePasswordModal, {}],
    ['NewAccessTokenModal', NewAccessTokenModal, { onsuccess: () => {} }],
  ])('%s leaves the next modal open when it succeeds after it was dismissed', async (_name, component, attrs) => {
    show(component, attrs);
    submit();
    app.modal.close();
    show(LogInModal);
    resolveRequest({ data: { type: 'access-tokens', id: '1' } });
    await settle();

    expect(root.querySelector('.LogInModal:not(.out)')).not.toBeNull();
  });

  test('hides itself, not the modal stacked on top of it', async () => {
    show(ChangePasswordModal);
    submit();
    show(LogInModal, {}, true);
    resolveRequest(null);
    await settle();

    expect(root.querySelector('.ChangePasswordModal')).toBeNull();
    expect(root.querySelector('.LogInModal:not(.out)')).not.toBeNull();
    expect(app.modal.modalList).toHaveLength(1);
  });

  test('can be submitted while it loads something else', () => {
    const onsubmit = jest.fn();
    const modal = show(UserSelectionModal, { title: 'Pick', selected: [user()], onsubmit });
    modal.loading = true;

    submit();

    expect(onsubmit).toHaveBeenCalledTimes(1);
  });

  test('can be submitted while it loads something else after a refused submit', async () => {
    const onsubmit = jest.fn();

    class SavingSelectionModal extends UserSelectionModal {
      onsubmit(e: SubmitEvent) {
        e.preventDefault();
        onsubmit();
        this.loading = true;
      }
    }

    const modal = show(SavingSelectionModal, { title: 'Pick', selected: [user()] });
    modal.loading = false;
    submit();
    modal.loaded();
    m.redraw.sync();
    modal.loading = true;

    submit();

    expect(onsubmit).toHaveBeenCalledTimes(2);
  });

  test("passes on a `false` that a subclass's `onsubmit` returns", () => {
    class ReturnsFalseModal extends FormModal {
      className = () => 'ReturnsFalseModal';
      title = () => 'Title';
      content = () => 'Content';
      onsubmit = () => false as any;
    }

    show(ReturnsFalseModal);

    expect(submit().defaultPrevented).toBe(true);
  });
});
