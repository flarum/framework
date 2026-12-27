import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/admin';
import CreateUserModal from '../../../../src/admin/components/CreateUserModal';
import AlertManager from '../../../../src/common/components/AlertManager';
import ModalManager from '../../../../src/common/components/ModalManager';
import RequestError from '../../../../src/common/utils/RequestError';

beforeAll(() => bootstrapAdmin());

describe('CreateUserModal', () => {
  const message = 'The username has already been taken.';
  let root: HTMLElement;
  let modal: CreateUserModal;
  let onCreated: jest.Mock;

  beforeAll(() => app.boot());

  beforeEach(() => {
    root = document.body.appendChild(document.createElement('div'));
    m.mount(root, { view: () => [m(ModalManager, { state: app.modal }), m(AlertManager, { state: app.alerts })] });

    onCreated = jest.fn();
    app.modal.show(CreateUserModal, { onCreated, oncreate: (vnode: any) => (modal = vnode.state) });
    m.redraw.sync();
    modal.username('ada');
    modal.email('ada@machine.local');
  });

  afterEach(() => {
    app.modal.close();
    app.alerts.clear();
    m.mount(root, null);
    root.remove();
    jest.restoreAllMocks();
  });

  // `onsubmit` doesn't return its promise; `finally` is the last call in the chain.
  function submit(): Promise<void> {
    const chainEnd = jest.spyOn(Promise.prototype, 'finally');
    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));

    return chainEnd.mock.results[0].value as Promise<void>;
  }

  function refusal() {
    const errors = [{ detail: message, source: { pointer: '/data/attributes/username' } }];

    return new RequestError(422, JSON.stringify({ errors }), {} as any, {} as XMLHttpRequest);
  }

  function createdUser() {
    return { data: { type: 'users', id: '2', attributes: { username: 'ada' } } };
  }

  function pageAlerts() {
    m.redraw.sync();

    return root.querySelector('.AlertManager')!.textContent;
  }

  function expectUsableModal() {
    m.redraw.sync();

    expect(root.querySelector('.Modal:not(.out) input[name=username]:enabled')).not.toBeNull();
    expect(modal.username()).toBe('ada');
    expect(modal.email()).toBe('ada@machine.local');
  }

  test('hides when the user is created', async () => {
    jest.spyOn(m, 'request').mockResolvedValue(createdUser() as never);

    await submit();

    expect(root.querySelector('.Modal:not(.out)')).toBeNull();
  });

  test('stays usable, without an unhandled rejection, when the API refuses the user', async () => {
    jest.spyOn(m, 'request').mockRejectedValue(refusal() as never);

    const submission = submit();
    m.redraw.sync();
    expect(root.querySelector('input[name=username]:disabled')).not.toBeNull();

    await expect(submission).resolves.toBeUndefined();

    expectUsableModal();
    expect(root.querySelector('.Modal')!.textContent).toContain(message);
    expect(pageAlerts()).toBe('');
  });

  test('keeps the submit button focusable while the request is pending, and sends no second one when it is clicked again', () => {
    const request = jest.spyOn(m, 'request').mockReturnValue(new Promise(() => {}));
    const submitButton = root.querySelector<HTMLButtonElement>('button[type=submit]')!;

    submitButton.click();
    m.redraw.sync();
    expect(request).toHaveBeenCalledTimes(1);

    submitButton.blur();
    submitButton.focus();
    expect(document.activeElement).toBe(submitButton);

    submitButton.click();
    expect(request).toHaveBeenCalledTimes(1);
  });

  test('sends no second request when it is submitted again before a redraw', () => {
    const request = jest.spyOn(m, 'request').mockReturnValue(new Promise(() => {}));
    const secondSubmit = new Event('submit', { cancelable: true }) as SubmitEvent;

    modal.onsubmit();
    modal.onsubmit(secondSubmit);

    expect(request).toHaveBeenCalledTimes(1);
    expect(secondSubmit.defaultPrevented).toBe(true);
  });

  test.each([
    ['an error', new Error('The response could not be stored.')],
    ['undefined', undefined],
  ])('stays usable, and reports the failure, when storing the created user throws %s', async (_thrown, reason) => {
    jest.spyOn(m, 'request').mockResolvedValue({} as never);
    jest.spyOn(app.store, 'pushPayload').mockImplementation(() => {
      throw reason;
    });

    const submission = submit();
    m.redraw.sync();
    expect(root.querySelector('input[name=username]:disabled')).not.toBeNull();

    await expect(submission).rejects.toBe(reason);

    expectUsableModal();
  });

  test.each([
    [
      'rethrows it',
      (error: RequestError) => {
        throw error;
      },
    ],
    ['rejects with it', (error: RequestError) => Promise.reject(error)],
  ])('reports the refused request when `onerror` %s', async (_outcome, onerror) => {
    const error = refusal();
    jest.spyOn(m, 'request').mockRejectedValue(error as never);
    modal.onerror = onerror;

    await expect(submit()).rejects.toBe(error);
  });

  test('shows the refusal in a page alert when `onerror` leaves it to the default handler', async () => {
    jest.spyOn(m, 'request').mockRejectedValue(refusal() as never);
    modal.onerror = async () => false;

    await expect(submit()).resolves.toBeUndefined();

    expectUsableModal();
    expect(pageAlerts()).toContain(message);
  });

  test('reports an error the default handler throws while showing the refusal', async () => {
    const error = new Error('The alert could not be shown.');
    jest.spyOn(m, 'request').mockRejectedValue(refusal() as never);
    jest.spyOn(app.alerts, 'show').mockImplementation(() => {
      throw error;
    });
    modal.onerror = async () => false;

    await expect(submit()).rejects.toBe(error);
  });

  test('shows no page alert when `onerror` handles the refusal and hides the modal', async () => {
    jest.spyOn(m, 'request').mockRejectedValue(refusal() as never);
    modal.onerror = () => modal.hide();

    await expect(submit()).resolves.toBeUndefined();

    expect(root.querySelector('.Modal.out')).not.toBeNull();
    expect(pageAlerts()).toBe('');
  });

  describe('dismissed while the request is pending', () => {
    let resolveRequest: (payload: unknown) => void;
    let rejectRequest: (reason: unknown) => void;

    beforeEach(() => {
      jest.spyOn(m, 'request').mockReturnValue(new Promise((resolve, reject) => ([resolveRequest, rejectRequest] = [resolve, reject])));
    });

    const clickClose = () => root.querySelector<HTMLElement>('.Modal-close button')!.click();

    const dismissals: [string, () => void | Promise<void>][] = [
      [
        'is fading out',
        () => {
          clickClose();
          expect(root.querySelector('.Modal.out')).not.toBeNull();
        },
      ],
      [
        'has faded out',
        async () => {
          clickClose();
          while (root.querySelector('.Modal')) await new Promise((resolve) => setTimeout(resolve, 10));
        },
      ],
      [
        'was closed without fading out',
        () => {
          app.modal.close();
          m.redraw.sync();
          expect(root.querySelector('.Modal')).toBeNull();
        },
      ],
    ];

    test.each(dismissals)('shows the refusal in a page alert when the modal %s', async (_state, dismiss) => {
      const submission = submit();
      await dismiss();
      rejectRequest(refusal());

      await expect(submission).resolves.toBeUndefined();

      expect(pageAlerts()).toContain(message);
      expect(root.querySelector('.AlertManager .Alert-dismiss')).not.toBeNull();
    });

    test.each(dismissals)('leaves the next modal open when the user is created after the modal %s', async (_state, dismiss) => {
      const openUsername = () => root.querySelector<HTMLInputElement>('.Modal:not(.out) input[name=username]');
      const submission = submit();
      await dismiss();
      app.modal.show(CreateUserModal, {}, true);
      while (!openUsername()) await new Promise((resolve) => setTimeout(resolve, 5));
      openUsername()!.value = 'grace';

      resolveRequest(createdUser());
      await submission;
      m.redraw.sync();

      expect(openUsername()?.value).toBe('grace');
      expect(onCreated).toHaveBeenCalledTimes(1);
    });

    test('reports an error the default handler does not show', async () => {
      const error = new Error('The response could not be read.');
      const submission = submit();
      clickClose();
      rejectRequest(error);

      await expect(submission).rejects.toBe(error);
    });
  });
});
