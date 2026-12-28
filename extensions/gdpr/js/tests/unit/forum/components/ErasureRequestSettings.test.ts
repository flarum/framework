import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import flatten from 'flat';
import { readFileSync } from 'fs';
import jsYaml from 'js-yaml';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import ErasureRequestSettings from '../../../../src/forum/components/ErasureRequestSettings';
import RequestErasureModal from '../../../../src/forum/components/RequestErasureModal';
import ErasureRequest from '../../../../src/common/models/ErasureRequest';

const testDir = dirname(fileURLToPath(import.meta.url));
const coreJsDir = resolve(testDir, '../../../../../../../framework/core/js');

const ERASE = 'Erase Account';
const VIEW = 'View Erasure Request';
const HELP = 'Requesting erasure will permanently delete your account';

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

  app.translator.addTranslations(flatten(jsYaml.load(readFileSync(resolve(testDir, '../../../../../resources/locale/en.yml'), 'utf8'))) as any);
});

let nextId = 1;

function request(status: string, processedAt: string | null = null) {
  return app.store.createRecord<ErasureRequest>('user-erasure-requests', {
    id: String(nextId++),
    attributes: { status, processedAt },
  });
}

function render(erasureRequest: ErasureRequest | false) {
  const user = { erasureRequest: () => erasureRequest };

  return mq(ErasureRequestSettings as any, { user });
}

const text = (out: any) => out.rootEl.textContent as string;

describe('ErasureRequestSettings', () => {
  it('offers to erase the account when there is no request', () => {
    const out = render(false);

    expect(text(out)).toContain(HELP);
    expect(text(out)).toContain(ERASE);
  });

  it.each([
    ['awaiting_user_confirmation', 'You should have received an email to confirm your account erasure request.'],
    ['user_confirmed', 'You have confirmed your account erasure request.'],
    ['processing', 'Your account erasure request is currently being processed.'],
    ['manual', 'Your account erasure request is currently being processed.'],
  ])('shows the status of an open %s request', (status, statusText) => {
    const out = render(request(status));

    expect(text(out)).toContain(statusText);
    expect(text(out)).toContain(VIEW);
    expect(text(out)).not.toContain(HELP);
    expect(text(out)).not.toContain(ERASE);
  });

  it.each([
    ['cancelled', null],
    ['processed', '2026-12-01T00:00:00+00:00'],
    ['manual', '2026-12-01T00:00:00+00:00'],
  ])('offers to erase the account again after a %s request', (status, processedAt) => {
    const out = render(request(status, processedAt));

    expect(text(out)).toContain(HELP);
    expect(text(out)).toContain(ERASE);
  });

  it('goes back to the original text once the open request is cancelled', () => {
    const open = request('user_confirmed');
    const out = render(open);
    expect(text(out)).toContain(VIEW);

    open.pushData({ attributes: { status: 'cancelled' } });
    out.redraw();

    expect(text(out)).toContain(HELP);
    expect(text(out)).toContain(ERASE);
  });

  it.each([
    ['no request', false],
    ['an open request', 'awaiting_user_confirmation'],
  ] as const)('opens the erasure modal from the button with %s', (_, status) => {
    const show = jest.spyOn(app.modal, 'show').mockImplementation(() => {});

    try {
      const out = render(status ? request(status) : false);
      out.click('.Button-gdprErasure');

      expect(show).toHaveBeenCalledWith(RequestErasureModal);
    } finally {
      show.mockRestore();
    }
  });
});

describe('ErasureRequest.statusForUser', () => {
  it.each([
    ['awaiting_user_confirmation', null, 'awaiting_user_confirmation'],
    ['user_confirmed', null, 'user_confirmed'],
    ['processing', null, 'processing'],
    ['manual', null, 'processing'],
    ['manual', '2026-12-01T00:00:00+00:00', 'processed'],
    ['processed', '2026-12-01T00:00:00+00:00', 'processed'],
  ])('shows %s (processedAt %s) as %s', (status, processedAt, expected) => {
    expect(request(status, processedAt).statusForUser()).toBe(expected);
  });
});
