import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import dayjs from 'dayjs';
import flatten from 'flat';
import { readFileSync } from 'fs';
import jsYaml from 'js-yaml';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import ErasureRequest from '../../../../src/common/models/ErasureRequest';
import ProcessErasureRequestModal from '../../../../src/forum/components/ProcessErasureRequestModal';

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

  // Only core's strings are loaded by the bootstrap, and a missing string
  // drops the date it was given.
  app.translator.addTranslations(flatten(jsYaml.load(readFileSync(resolve(testDir, '../../../../../resources/locale/en.yml'), 'utf8'))) as any);
});

const MINUTE = 60 * 1000;
const DAY = 24 * 60 * MINUTE;

/** The request's timestamps, as the modal shows them. */
function timestamps(createdAt: Date, userConfirmedAt: Date | null, autoAttempts = 0, decision: object = {}) {
  const request = {
    createdAt: () => createdAt,
    userConfirmedAt: () => userConfirmedAt,
    autoAttempts: () => autoAttempts,
    reason: () => null,
    user: () => app.session.user,
    status: () => 'user_confirmed',
    modeChosen: () => false,
    processedMode: () => null,
    processedBy: () => false,
    ...decision,
  };
  const modal = Object.assign(Object.create(ProcessErasureRequestModal.prototype), { attrs: { request }, request, comments: () => '' });
  const items = modal.fields();

  return mq({ view: () => items.get('timestamps') });
}

describe('ProcessErasureRequestModal', () => {
  it('shows the date a confirmed request becomes eligible for automatic processing', () => {
    const confirmedAt = new Date(Date.now() - 18 * MINUTE);

    // gdpr:process-erase-requests takes requests confirmed at least 30 days ago.
    const eligibleAt = dayjs(confirmedAt.getTime() + 30 * DAY);

    const times = timestamps(confirmedAt, confirmedAt).find('time');
    const eligible = times[times.length - 1];

    expect(eligible.getAttribute('datetime')).toBe(eligibleAt.format());
    expect(eligible.textContent).toBe(app.translator.formatDateTime(eligibleAt, 'core.lib.datetime_formats.fullTime'));
  });

  it('shows no eligibility date until the request is confirmed', () => {
    const createdAt = new Date(Date.now() - 18 * MINUTE);

    expect(timestamps(createdAt, null).find('time')).toHaveLength(1);
  });

  it('shows manual action notice instead of eligibility date after three failed automatic attempts', () => {
    const confirmedAt = new Date(Date.now() - 31 * DAY);
    const out = timestamps(confirmedAt, confirmedAt, 3);

    expect(out.find('time')).toHaveLength(2);
    expect(out.rootEl.textContent).toContain('Automatic processing failed after repeated attempts and requires manual action.');
    expect(out.rootEl.textContent).not.toContain('Eligible for auto-processing');
  });

  describe('the method an earlier moderator chose', () => {
    const confirmedAt = new Date(Date.now() - 5 * DAY);
    const chose = (mode: string, by: string | null = 'Mel') => ({
      modeChosen: () => true,
      processedMode: () => mode,
      processedBy: () => by && { displayName: () => by },
    });
    const allow = (anonymization: boolean, deletion: boolean) =>
      app.forum.pushAttributes({ erasureAnonymizationAllowed: anonymization, erasureDeletionAllowed: deletion });
    const text = (decision: object, autoAttempts = 0, userConfirmedAt: Date | null = confirmedAt) =>
      timestamps(confirmedAt, userConfirmedAt, autoAttempts, decision).rootEl.textContent;

    beforeEach(() => allow(true, true));

    it('is shown with who chose it', () => {
      expect(text(chose('anonymization'))).toContain('Mel chose to anonymize the user, but it failed. Auto-processing will use that method again.');
      expect(text(chose('deletion'))).toContain('Mel chose to delete the user, but it failed. Auto-processing will use that method again.');
    });

    it('is shown when the moderator no longer exists', () => {
      expect(text(chose('deletion', null))).toContain('[deleted] chose to delete the user');
    });

    it('is not shown for a mode no moderator chose', () => {
      expect(text({ ...chose('deletion'), modeChosen: () => false })).not.toContain('chose');
    });

    it('is not shown once that method is disabled, as it is not used', () => {
      allow(true, false);
      expect(text(chose('deletion'))).not.toContain('chose');

      allow(false, true);
      expect(text(chose('anonymization'))).not.toContain('chose');
    });

    it.each(['processing', 'processed'])('is not shown for a request that is %s', (status) => {
      expect(text({ ...chose('deletion'), status: () => status })).not.toContain('chose');
    });

    it('is hidden while another choice is sent, and updated if that fails', async () => {
      app.store.models['user-erasure-requests'] = ErasureRequest;

      const payload = (mode: string, by: string) =>
        ({
          data: {
            type: 'user-erasure-requests',
            id: '1',
            attributes: { status: 'user_confirmed', modeChosen: true, processedMode: mode, createdAt: confirmedAt, userConfirmedAt: confirmedAt },
            relationships: { user: { data: { type: 'users', id: '5' } }, processedBy: { data: { type: 'users', id: by } } },
          },
          included: [
            { type: 'users', id: '5', attributes: { username: 'toby', displayName: 'Toby' } },
            { type: 'users', id: '8', attributes: { username: 'mel', displayName: 'Mel' } },
            { type: 'users', id: '9', attributes: { username: 'ann', displayName: 'Ann' } },
          ],
        }) as any;
      const request = app.store.pushPayload<ErasureRequest>(payload('deletion', '8')) as ErasureRequest;

      let fail!: (error: Error) => void;
      jest.spyOn(app, 'confirm').mockResolvedValue(true as any);
      jest.spyOn(request, 'save').mockImplementation(() => new Promise((_, reject) => (fail = reject)) as any);
      const find = jest.spyOn(app.store, 'find').mockImplementation((async () => app.store.pushPayload(payload('anonymization', '9'))) as any);

      const modal = Object.assign(Object.create(ProcessErasureRequestModal.prototype), {
        attrs: { request },
        request,
        comments: () => '',
      });
      const shown = () => mq({ view: () => modal.fields().get('timestamps') }).rootEl.textContent;

      expect(shown()).toContain('Mel chose to delete');

      await modal.process('anonymization');
      expect(shown()).not.toContain('chose');
      expect(mq({ view: () => modal.fields().toArray() }).find('.Form-group .Button[disabled]')).toHaveLength(2);

      fail(new Error('500'));
      await new Promise((done) => setTimeout(done, 0));

      expect(find).toHaveBeenCalledWith('users', '5', { include: 'erasureRequest.processedBy' }, expect.anything());
      expect(modal.loadingAnonymization).toBe(false);
      expect(shown()).toContain('Ann chose to anonymize');

      find.mockImplementation((() => Promise.reject(new Error('offline'))) as any);
      await modal.process('deletion');
      fail(new Error('offline'));
      await new Promise((done) => setTimeout(done, 0));

      expect(modal.loadingDeletion).toBe(false);
      expect(shown()).not.toContain('chose');
    });

    it('is not shown once automatic processing has given up', () => {
      expect(text(chose('deletion'), 3)).not.toContain('chose');
    });
  });

  it('leaves the error on the page when it was dismissed before the request failed', async () => {
    const request = { user: () => app.session.user, save: () => Promise.reject(new Error('500')) };
    const find = jest.spyOn(app.store, 'find').mockResolvedValue({} as any);
    find.mockClear();
    jest.spyOn(app, 'confirm').mockResolvedValue(true as any);

    const modal = Object.assign(Object.create(ProcessErasureRequestModal.prototype), {
      attrs: { request },
      request,
      comments: () => '',
      isDismissed: () => true,
    });

    await modal.process('anonymization');
    await new Promise((done) => setTimeout(done, 0));

    // The next request removes the last one's error alert.
    expect(find).not.toHaveBeenCalled();
  });

  it('takes the request off the list once it is handled', async () => {
    const request = { user: () => app.session.user, save: async () => request, data: { type: 'user-erasure-requests' }, id: () => '1' };
    const handled = jest.fn();
    const hide = jest.fn();

    app.erasureRequests = { handled } as any;
    jest.spyOn(app, 'confirm').mockResolvedValue(true as any);
    jest.spyOn(app.store, 'remove').mockImplementation(() => {});

    const modal = Object.assign(Object.create(ProcessErasureRequestModal.prototype), { attrs: { request }, request, comments: () => '', hide });

    await modal.process('anonymization');
    await new Promise((done) => setTimeout(done, 0));

    expect(handled).toHaveBeenCalledWith(request);
    expect(hide).toHaveBeenCalledTimes(1);
  });
});
