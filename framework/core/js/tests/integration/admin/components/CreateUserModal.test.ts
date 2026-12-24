import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/admin';
import CreateUserModal from '../../../../src/admin/components/CreateUserModal';
import ModalManagerState from '../../../../src/common/states/ModalManagerState';
import RequestError from '../../../../src/common/utils/RequestError';

beforeAll(() => bootstrapAdmin());

describe('CreateUserModal', () => {
  let root: HTMLElement;

  beforeAll(() => app.boot());

  beforeEach(() => {
    root = document.body.appendChild(document.createElement('div'));
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
    jest.restoreAllMocks();
  });

  function mountFilledModal() {
    const animateHide = jest.fn();
    let modal!: CreateUserModal;
    m.mount(root, {
      view: () =>
        m(CreateUserModal as any, {
          state: new ModalManagerState(),
          animateShow: () => {},
          animateHide,
          oncreate: (vnode: any) => (modal = vnode.state),
        }),
    });
    modal.username('ada');
    modal.email('ada@machine.local');

    return { modal, animateHide };
  }

  // Jest owns the unhandled rejection event, so the end of the modal's promise chain is checked instead.
  function submit(): Promise<void> {
    const chainEnd = jest.spyOn(Promise.prototype, 'finally');
    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));

    return chainEnd.mock.results[0].value as Promise<void>;
  }

  function refuseRequest() {
    const error = new RequestError(422, '{"errors":[]}', {} as any, {} as XMLHttpRequest);
    jest.spyOn(m, 'request').mockRejectedValue(error as never);

    return error;
  }

  test('stays usable, without an unhandled rejection, when the API refuses the user', async () => {
    const message = 'The username has already been taken.';
    const errors = [{ detail: message, source: { pointer: '/data/attributes/username' } }];
    jest
      .spyOn(m, 'request')
      .mockImplementation(((options: any) =>
        Promise.reject(new RequestError(422, JSON.stringify({ errors }), options, {} as XMLHttpRequest))) as never);

    const { modal, animateHide } = mountFilledModal();

    root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
    m.redraw.sync();
    expect(root.querySelector('input[name=username]:disabled')).not.toBeNull();

    // Jest itself fails the test on an unhandled rejection, but only while the test is still running.
    await new Promise((resolve) => setTimeout(resolve, 10));
    m.redraw.sync();

    expect(root.textContent).toContain(message);
    expect(root.querySelector('input[name=username]:disabled')).toBeNull();
    expect(animateHide).not.toHaveBeenCalled();
    expect(modal.username()).toBe('ada');
    expect(modal.email()).toBe('ada@machine.local');
  });

  test('stays usable, and reports the error, when storing the created user fails', async () => {
    const error = new Error('The response could not be stored.');
    jest.spyOn(m, 'request').mockResolvedValue({} as never);
    jest.spyOn(app.store, 'pushPayload').mockImplementation(() => {
      throw error;
    });

    const { modal, animateHide } = mountFilledModal();

    const submission = submit();
    m.redraw.sync();
    expect(root.querySelector('input[name=username]:disabled')).not.toBeNull();

    await expect(submission).rejects.toBe(error);
    m.redraw.sync();

    expect(root.querySelector('input[name=username]:disabled')).toBeNull();
    expect(animateHide).not.toHaveBeenCalled();
    expect(modal.username()).toBe('ada');
    expect(modal.email()).toBe('ada@machine.local');
  });

  test('reports the refused request when `onerror` rethrows it', async () => {
    const error = refuseRequest();
    const { modal } = mountFilledModal();
    modal.onerror = (requestError) => {
      throw requestError;
    };

    await expect(submit()).rejects.toBe(error);
  });

  test.each([
    ['is fading out', () => root.querySelector('.Modal')!.classList.add('out')],
    ['was removed', () => root.remove()],
  ])('reports the refused request when the dismissed modal %s', async (_state, dismiss) => {
    const error = refuseRequest();
    mountFilledModal();

    const submission = submit();
    dismiss();

    await expect(submission).rejects.toBe(error);
  });
});
