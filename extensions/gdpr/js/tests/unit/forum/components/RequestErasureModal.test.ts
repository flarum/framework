import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Stream from 'flarum/common/utils/Stream';
import flatten from 'flat';
import { readFileSync } from 'fs';
import jsYaml from 'js-yaml';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import RequestErasureModal from '../../../../src/forum/components/RequestErasureModal';

const testDir = dirname(fileURLToPath(import.meta.url));
const coreJsDir = resolve(testDir, '../../../../../../../framework/core/js');

beforeAll(() => {
  const cwd = process.cwd();

  try {
    process.chdir(coreJsDir);
    bootstrapForum();
  } finally {
    process.chdir(cwd);
  }

  app.boot();

  app.translator.addTranslations(flatten(jsYaml.load(readFileSync(resolve(testDir, '../../../../../resources/locale/en.yml'), 'utf8'))) as any);
});

function fieldsForStatus(status: string, reason: string | null = null, processedAt: Date | null = null) {
  const request = { id: () => '1', status: () => status, reason: () => reason, processedAt: () => processedAt };
  const modal = {
    user: { erasureRequest: () => request },
    reason: Stream(''),
    password: Stream(''),
    loading: false,
    oncancel: RequestErasureModal.prototype.oncancel,
  };

  return RequestErasureModal.prototype.fields.call(modal as any);
}

describe('RequestErasureModal', () => {
  it('shows the cancel button for awaiting_user_confirmation and user_confirmed requests', () => {
    for (const status of ['awaiting_user_confirmation', 'user_confirmed']) {
      const items = fieldsForStatus(status);
      expect(items.has('status')).toBe(true);
      expect(items.has('cancel')).toBe(true);
    }
  });

  it('hides the cancel button while a request is processing or an open manual request', () => {
    for (const status of ['processing', 'manual']) {
      const items = fieldsForStatus(status);
      expect(items.has('status')).toBe(true);
      expect(items.has('cancel')).toBe(false);

      const out = mq({ view: () => items.get('status') });
      expect(out.rootEl.textContent).toContain('Your account erasure request is currently being processed.');
    }
  });

  it('shows the request form when erasureRequest() returns false (no related model)', () => {
    const modal = {
      user: { erasureRequest: () => false },
      reason: Stream(''),
      password: Stream(''),
      loading: false,
      oncancel: RequestErasureModal.prototype.oncancel,
    };

    const items = RequestErasureModal.prototype.fields.call(modal as any);
    expect(items.has('status')).toBe(false);
    expect(items.has('submit')).toBe(true);
  });

  it('shows the request form for cancelled, processed, and completed manual requests', () => {
    for (const [status, processedAt] of [
      ['cancelled', null],
      ['processed', new Date()],
      ['manual', new Date()],
    ] as const) {
      const items = fieldsForStatus(status, null, processedAt);
      expect(items.has('status')).toBe(false);
      expect(items.has('submit')).toBe(true);
    }
  });

  it('resets loading when cancelling fails', async () => {
    const originalRequest = app.request;
    app.request = () => Promise.reject(new Error('403 Forbidden'));

    try {
      const modal: any = {
        loading: false,
        user: { erasureRequest: () => ({ id: () => '1' }) },
      };

      RequestErasureModal.prototype.oncancel.call(modal, new Event('click'));
      expect(modal.loading).toBe(true);

      await new Promise((resolvePromise) => setTimeout(resolvePromise, 0));

      expect(modal.loading).toBe(false);
    } finally {
      app.request = originalRequest;
    }
  });
});
