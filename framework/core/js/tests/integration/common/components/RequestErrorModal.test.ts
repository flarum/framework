import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import RequestErrorModal from '../../../../src/common/components/RequestErrorModal';
import RequestError from '../../../../src/common/utils/RequestError';
import ModalManagerState from '../../../../src/common/states/ModalManagerState';
import mq from 'mithril-query';
import { jest } from '@jest/globals';

beforeAll(() => bootstrapForum());

describe('RequestErrorModal', () => {
  const dump = '<script> Sfdump = window.Sfdump || (function (doc) {})(document); </script><pre class=sf-dump>"value"</pre>';

  const modal = (responseText: string, formattedError: string[] = []) => {
    const xhr = { status: 500, statusText: 'Error' } as XMLHttpRequest;
    const error = new RequestError(500, responseText, { method: 'GET', url: '/api/users' }, xhr);

    return mq(RequestErrorModal, { error, formattedError, state: new ModalManagerState(), animateShow: jest.fn(), animateHide: jest.fn() });
  };

  test('it frames dumped output without access to the forum', () => {
    const frame = modal(dump).first('iframe');

    expect(frame.getAttribute('srcdoc')).toBe(dump);
    expect(frame.getAttribute('sandbox')).toBe('allow-scripts allow-popups');
  });

  test('it frames dumped output that precedes a JSON response', () => {
    expect(modal(dump + '{"data":[]}')).toHaveElement('iframe');
  });

  test.each([
    ['details', { errors: [{ detail: dump }] }, [dump]],
    ['other content', { message: dump }, []],
  ])("it shows a JSON error's %s as text", (_, response, formattedError) => {
    const view = modal(JSON.stringify(response), formattedError);

    expect(view).not.toHaveElement('iframe');
    expect(view.first('.Modal-body').textContent).toContain('Sfdump = window.Sfdump');
  });
});
