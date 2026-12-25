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

  beforeAll(() => app.boot());

  beforeEach(() => {
    root = document.body.appendChild(document.createElement('div'));
    m.mount(root, { view: () => [m(ModalManager, { state: app.modal }), m(AlertManager, { state: app.alerts })] });

    app.modal.show(CreateUserModal, { oncreate: (vnode: any) => (modal = vnode.state) });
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

  // Jest owns the unhandled rejection event, so the end of the modal's promise chain is checked instead.
  function submit(): Promise<void> {
    const chainEnd = jest.spyOn(Promise.prototype, 'finally');
    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));

    return chainEnd.mock.results[0].value as Promise<void>;
  }

  function refusal() {
    const errors = [{ detail: message, source: { pointer: '/data/attributes/username' } }];

    return new RequestError(422, JSON.stringify({ errors }), {} as any, {} as XMLHttpRequest);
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

  test('sends no second request when the submit button is clicked again while the first is pending', () => {
    const request = jest.spyOn(m, 'request').mockReturnValue(new Promise(() => {}));
    const submitButton = root.querySelector<HTMLButtonElement>('button[type=submit]')!;

    submitButton.click();
    m.redraw.sync();
    expect(request).toHaveBeenCalledTimes(1);

    submitButton.click();
    expect(request).toHaveBeenCalledTimes(1);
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

  test('shows no page alert when `onerror` handles the refusal and hides the modal', async () => {
    jest.spyOn(m, 'request').mockRejectedValue(refusal() as never);
    modal.onerror = () => modal.hide();

    await expect(submit()).resolves.toBeUndefined();

    expect(root.querySelector('.Modal.out')).not.toBeNull();
    expect(pageAlerts()).toBe('');
  });

  describe('dismissed while the request is pending', () => {
    let rejectRequest: (reason: unknown) => void;

    beforeEach(() => {
      jest.spyOn(m, 'request').mockReturnValue(new Promise((_resolve, reject) => (rejectRequest = reject)));
    });

    const clickClose = () => root.querySelector<HTMLElement>('.Modal-close button')!.click();

    test.each([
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
    ])('shows the refusal in a page alert when the modal %s', async (_state, dismiss) => {
      const submission = submit();
      await dismiss();
      rejectRequest(refusal());

      await expect(submission).resolves.toBeUndefined();

      expect(pageAlerts()).toContain(message);
      expect(root.querySelector('.AlertManager .Alert-dismiss')).not.toBeNull();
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
