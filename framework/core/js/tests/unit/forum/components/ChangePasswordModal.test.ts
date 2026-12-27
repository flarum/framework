import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import ChangePasswordModal from '../../../../src/forum/components/ChangePasswordModal';
import RequestError from '../../../../src/common/utils/RequestError';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

function requestError(status: number): RequestError {
  const error = new RequestError(status, '', { url: '/api/forgot' } as any, {} as any);
  error.alert = { type: 'error', content: 'The default message' };

  return error;
}

describe('ChangePasswordModal', () => {
  test('says to wait when there have been too many reset requests', () => {
    const modal = Object.create(ChangePasswordModal.prototype) as ChangePasswordModal;
    (modal as any).onready = () => {};
    const error = requestError(429);

    modal.onerror(error);

    expect(error.alert!.content).toEqual(app.translator.trans('core.forum.change_password.too_many_requests_message'));
    expect(error.alert!.content).not.toEqual('The default message');
  });
});
