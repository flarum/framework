import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Stream from 'flarum/common/utils/Stream';
import flatten from 'flat';
import { readFileSync } from 'fs';
import jsYaml from 'js-yaml';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import { jest } from '@jest/globals';
import ModalManager from 'flarum/common/components/ModalManager';
import Model from 'flarum/common/Model';
import User from 'flarum/common/models/User';
import RequestError from 'flarum/common/utils/RequestError';
import RequestErasureModal from '../../../../src/forum/components/RequestErasureModal';
import ErasureRequest from '../../../../src/common/models/ErasureRequest';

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
  app.store.models['user-erasure-requests'] = ErasureRequest;
  User.prototype.erasureRequest = Model.hasOne<ErasureRequest>('erasureRequest');

  app.translator.addTranslations(flatten(jsYaml.load(readFileSync(resolve(testDir, '../../../../../resources/locale/en.yml'), 'utf8'))) as any);
});

let nextId = 100;

function fieldsForStatus(status: string, reason: string | null = null, processedAt: string | null = null) {
  const request = app.store.createRecord<ErasureRequest>('user-erasure-requests', {
    id: String(nextId++),
    attributes: { status, reason, processedAt },
  });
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
      ['processed', '2026-12-01T00:00:00+00:00'],
      ['manual', '2026-12-01T00:00:00+00:00'],
    ] as const) {
      const items = fieldsForStatus(status, null, processedAt);
      expect(items.has('status')).toBe(false);
      expect(items.has('submit')).toBe(true);
    }
  });

  it('shows the request form again after cancelling', async () => {
    const originalRequest = app.request;
    let hidden = 0;
    app.request = () => Promise.resolve() as any;

    try {
      const request = app.store.createRecord<ErasureRequest>('user-erasure-requests', {
        id: '1',
        attributes: { status: 'user_confirmed', reason: null },
      });
      const modal: any = {
        loading: false,
        user: { erasureRequest: () => request },
        reason: Stream(''),
        password: Stream(''),
        oncancel: RequestErasureModal.prototype.oncancel,
        hide: () => hidden++,
      };

      expect(RequestErasureModal.prototype.fields.call(modal).has('cancel')).toBe(true);

      modal.oncancel(new Event('click'));
      await new Promise((resolvePromise) => setTimeout(resolvePromise, 0));

      const items = RequestErasureModal.prototype.fields.call(modal);
      expect(items.has('cancel')).toBe(false);
      expect(items.has('submit')).toBe(true);
      expect(hidden).toBe(1);
    } finally {
      app.request = originalRequest;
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

  describe('when the request is refused', () => {
    let root: HTMLElement;

    beforeEach(() => {
      app.translator.addTranslations({ 'flarum-gdpr.forum.request_erasure.too_many_requests_message': 'Please wait a few minutes.' });
      root = document.body.appendChild(document.createElement('div'));
      m.mount(root, { view: () => m(ModalManager, { state: app.modal }) });
      app.modal.show(RequestErasureModal);
      m.redraw.sync();
    });

    afterEach(() => {
      app.modal.close();
      m.mount(root, null);
      root.remove();
      jest.restoreAllMocks();
    });

    async function submit(response: Promise<unknown>) {
      jest.spyOn(m, 'request').mockReturnValueOnce(response as any);
      root.querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }));
      await new Promise((resolvePromise) => setTimeout(resolvePromise, 0));
      m.redraw.sync();
    }

    const refusal = (status: number, detail = '') =>
      Promise.reject(new RequestError(status, JSON.stringify({ errors: [{ detail }] }), {} as any, {} as XMLHttpRequest));

    it('says to wait after too many wrong passwords', async () => {
      await submit(refusal(429));

      expect(root.querySelector('.Modal-alert')!.textContent).toContain('Please wait a few minutes.');
    });

    it('drops the error once the request is accepted', async () => {
      await submit(refusal(422, 'Incorrect password'));
      expect(root.querySelector('.Modal-alert')!.textContent).toContain('Incorrect password');

      await submit(Promise.resolve({ data: { type: 'user-erasure-requests', id: '900', attributes: { status: 'awaiting_user_confirmation' } } }));
      expect(root.querySelector('.Modal-alert')).toBeNull();
    });
  });
});
