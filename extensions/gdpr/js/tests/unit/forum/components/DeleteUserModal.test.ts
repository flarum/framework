import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import flatten from 'flat';
import { readFileSync } from 'fs';
import jsYaml from 'js-yaml';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import DeleteUserModal from '../../../../src/forum/components/DeleteUserModal';

const testDir = dirname(fileURLToPath(import.meta.url));
const coreJsDir = resolve(testDir, '../../../../../../../framework/core/js');

const DEFAULT = 'Erase using default action';
const ANONYMIZE = 'Anonymize user';
const DELETE = 'Delete user';
const NONE = 'No erasure method is enabled.';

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

function modal(allowed: string[], defaultMode: string, deleteUser: (body?: object) => Promise<void> = () => Promise.resolve()) {
  app.forum.pushAttributes({
    erasureAnonymizationAllowed: allowed.includes('anonymization'),
    erasureDeletionAllowed: allowed.includes('deletion'),
    erasureDefaultMode: defaultMode,
  });

  const animateHide = jest.fn();
  const user = { displayName: () => 'Toby', delete: deleteUser };
  const out = mq(DeleteUserModal as any, { user, state: {}, animateShow: () => {}, animateHide });

  return { out, animateHide };
}

const button = (out: any, label: string) => out.find('.Modal-body .Button').find((el: HTMLElement) => el.textContent === label);
const labels = (out: any) => out.find('.Modal-body .Button').map((el: HTMLElement) => el.textContent);
const settle = () => new Promise((done) => setTimeout(done, 0));

describe('DeleteUserModal', () => {
  it.each([
    [DEFAULT, undefined],
    [ANONYMIZE, { gdprMode: 'anonymization' }],
    [DELETE, { gdprMode: 'deletion' }],
  ])('can be used again after "%s" is refused', async (label, body) => {
    const deleteUser = jest.fn(() => Promise.reject(new Error('422')));
    const { out, animateHide } = modal(['anonymization', 'deletion'], 'anonymization', deleteUser as any);

    button(out, label).click();
    out.redraw();
    expect(button(out, label).disabled).toBe(true);

    await settle();
    out.redraw();

    expect(out.find('.Button.loading, .Modal-body .Button[disabled]')).toHaveLength(0);
    expect(animateHide).not.toHaveBeenCalled();
    expect(deleteUser.mock.calls).toEqual([body ? [body] : []]);
  });

  it('takes no other action while one is being sent', () => {
    const { out } = modal(['anonymization', 'deletion'], 'anonymization', () => new Promise(() => {}));

    button(out, ANONYMIZE).click();
    out.redraw();

    expect(out.find('.Modal-body .Button[disabled]')).toHaveLength(3);
    expect(out.find('.Modal-body .Button.loading')).toHaveLength(1);
  });

  it('closes once the user is erased', async () => {
    const { out, animateHide } = modal(['anonymization'], 'anonymization');

    button(out, DEFAULT).click();
    await settle();

    expect(animateHide).toHaveBeenCalledTimes(1);
  });

  it.each([
    [['anonymization', 'deletion'], 'anonymization', [DEFAULT, ANONYMIZE, DELETE]],
    [['anonymization'], 'anonymization', [DEFAULT]],
    [['deletion'], 'deletion', [DEFAULT]],
    [['anonymization'], 'deletion', [ANONYMIZE]],
    [['deletion'], 'anonymization', [DELETE]],
  ])('with %j enabled and %s as the default, offers %j', (allowed, defaultMode, expected) => {
    const { out } = modal(allowed, defaultMode);

    expect(labels(out)).toEqual(expected);
    expect(out.rootEl.textContent).not.toContain(NONE);
  });

  it('says so when no method is enabled', () => {
    const { out } = modal([], 'anonymization');

    expect(labels(out)).toEqual([]);
    expect(out.rootEl.textContent).toContain(NONE);
  });
});
