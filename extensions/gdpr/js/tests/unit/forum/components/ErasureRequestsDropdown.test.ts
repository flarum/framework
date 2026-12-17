import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import ErasureRequest from '../../../../src/common/models/ErasureRequest';
import ErasureRequestsDropdown from '../../../../src/forum/components/ErasureRequestsDropdown';

const coreJsDir = resolve(dirname(fileURLToPath(import.meta.url)), '../../../../../../../framework/core/js');

beforeAll(() => {
  const cwd = process.cwd();

  try {
    process.chdir(coreJsDir);
    bootstrapForum();
  } finally {
    process.chdir(cwd);
  }

  app.boot();
  app.store.models['user-erasure-requests'] = ErasureRequest;
});

describe('ErasureRequestsDropdown', () => {
  it.each([false, true])('counts every waiting request, not only those loaded (list loaded: %s)', (loaded) => {
    app.forum.pushAttributes({ erasureRequestCount: 25 });
    app.store.pushPayload({ data: [{ type: 'user-erasure-requests', id: '1', attributes: {} }] } as any);

    const dropdown = Object.assign(Object.create(ErasureRequestsDropdown.prototype), { attrs: { state: { hasItems: () => loaded } } });

    expect(dropdown.getUnreadCount()).toBe(25);
    expect(dropdown.getNewCount()).toBe(25);
  });
});
