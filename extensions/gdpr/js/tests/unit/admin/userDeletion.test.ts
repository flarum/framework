import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import BulkResultModal from 'flarum/admin/components/resource/BulkResultModal';
import ResourceActionModal from 'flarum/admin/components/resource/ResourceActionModal';
import ResourceDeleteModal from 'flarum/admin/components/resource/ResourceDeleteModal';
import saveSettings from 'flarum/admin/utils/saveSettings';
import type { ResourceAction } from 'flarum/common/resource/actions';
import type ResourceDefinition from 'flarum/common/resource/ResourceDefinition';
import { jest } from '@jest/globals';
import flatten from 'flat';
import { readFileSync } from 'fs';
import jsYaml from 'js-yaml';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import '../../../src/admin';

const testDir = dirname(fileURLToPath(import.meta.url));
const coreJsDir = resolve(testDir, '../../../../../../framework/core/js');

const ANONYMIZED = 'flarum-gdpr.admin.userlist.delete.anonymization_confirmation';
const DELETED = 'core.admin.resource.delete.confirmation';
const POSTS_KEPT = 'core.admin.users.delete_confirmation';
const POSTS_DELETED = 'flarum-gdpr.admin.userlist.delete.deletion_confirmation';
const NOT_ENABLED = 'flarum-gdpr.admin.userlist.delete.default_not_enabled';
const IRREVERSIBLE = 'core.lib.resource.bulk.delete_confirmation';

beforeAll(() => {
  const cwd = process.cwd();

  try {
    process.chdir(coreJsDir);
    bootstrapAdmin();
  } finally {
    process.chdir(cwd);
  }

  app.boot();

  app.translator.addTranslations(flatten(jsYaml.load(readFileSync(resolve(testDir, '../../../../resources/locale/en.yml'), 'utf8'))) as any);

  // The bundle registers a lazy module once its chunk has loaded.
  flarum.reg.add('core', 'admin/components/resource/ResourceActionModal', ResourceActionModal);
  flarum.reg.add('core', 'admin/components/resource/ResourceDeleteModal', ResourceDeleteModal);
});

function setting(defaultMode: string, anonymization: unknown, deletion: unknown) {
  return {
    'flarum-gdpr.default-erasure': defaultMode,
    'flarum-gdpr.allow-anonymization': anonymization,
    'flarum-gdpr.allow-deletion': deletion,
  };
}

function definition(type: string): ResourceDefinition {
  const definition = app.resources.get(type);
  definition.descriptor = { rowAbilities: { delete: 'canDelete' } } as any;

  return definition;
}

function record(type: string, id: string) {
  return app.store.pushObject({ type, id, attributes: { displayName: 'Toby', nameSingular: 'Toby', canDelete: true } } as any)!;
}

const modalAttrs = { state: {}, animateShow: () => {}, animateHide: () => {} };

function rowDialog(type = 'users') {
  return mq(ResourceDeleteModal as any, { ...modalAttrs, definition: definition(type), model: record(type, '7') });
}

function bulkDialog(type = 'users', action?: ResourceAction) {
  const users = definition(type);

  return mq(ResourceActionModal as any, {
    ...modalAttrs,
    definition: users,
    action: action ?? users.resourceActions().get('delete'),
    models: [record(type, '7'), record(type, '8')],
    context: {},
  });
}

function resultDialog() {
  const users = definition('users');
  const summary = { ok: [record('users', '7'), record('users', '8')], failed: [], skipped: [record('users', '9')] };

  return mq(BulkResultModal as any, { ...modalAttrs, definition: users, action: users.resourceActions().get('delete'), summary });
}

function sentences(dialog: any, count = 1): string[] {
  return [ANONYMIZED, DELETED, POSTS_KEPT, POSTS_DELETED, NOT_ENABLED, IRREVERSIBLE].flatMap((key) => {
    const times = dialog.rootEl.textContent.split(app.translator.trans(key, { name: 'Toby', count }, true)).length - 1;

    return Array(times).fill(key);
  });
}

const submit = (dialog: any) => dialog.find('.Button[type=submit]').map((button: HTMLElement) => button.textContent);
const anonymizeLabel = () => app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymize_button', {}, true);
const deleteLabel = () => app.translator.trans('core.lib.resource.bulk.delete_label', {}, true);

const title = (dialog: any) => dialog.first('.App-titleControl').textContent;
const anonymizeTitle = (count: number) => app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymization_confirmation_title', { count }, true);

const notAvailableTitle = () => app.translator.trans('flarum-gdpr.admin.userlist.delete.default_not_enabled_title', {}, true);

describe('the delete dialogs of the user list', () => {
  it.each([
    [true, false],
    ['1', '0'],
    ['1', '1'],
  ])('with anonymization as the default (%j, %j), say that the user is anonymized and the posts stay', (anonymization, deletion) => {
    app.data.settings = setting('anonymization', anonymization, deletion) as any;

    expect(sentences(rowDialog())).toEqual([ANONYMIZED, POSTS_KEPT, IRREVERSIBLE]);
    expect(title(rowDialog())).toBe(anonymizeTitle(1));

    expect(sentences(bulkDialog())).toEqual([POSTS_KEPT, IRREVERSIBLE]);
    expect(title(bulkDialog())).toBe(anonymizeTitle(2));
  });

  it('in anonymization mode, name the action on the buttons and in the result', () => {
    app.data.settings = setting('anonymization', '1', '0') as any;

    expect(submit(rowDialog())).toEqual([anonymizeLabel()]);
    expect(submit(bulkDialog())).toEqual([anonymizeLabel()]);
    expect(title(resultDialog())).toBe(anonymizeLabel());
    expect(resultDialog().rootEl.textContent).toContain(app.translator.trans('core.lib.resource.bulk.result_processed', { count: 2 }, true));
    expect(resultDialog().rootEl.textContent).toContain(app.translator.trans('core.lib.resource.bulk.result_skipped', { count: 1 }, true));
  });

  it('in anonymization mode, keep the action the built-in delete under another icon', () => {
    const action = () => definition('users').resourceActions().get('delete');

    app.data.settings = setting('deletion', '0', '1') as any;
    const deletion = action();

    app.data.settings = setting('anonymization', '1', '0') as any;

    expect(action().key).toBe(deletion.key);
    expect(action().icon).not.toBe(deletion.icon);
  });

  it('in deletion mode, keep the wording of a deletion', () => {
    app.data.settings = setting('deletion', '0', '1') as any;

    expect(submit(rowDialog())).toEqual([deleteLabel()]);
    expect(submit(bulkDialog())).toEqual([deleteLabel()]);
    expect(title(resultDialog())).toBe(app.translator.trans('core.lib.resource.bulk.delete_result_title', {}, true));
    expect(resultDialog().rootEl.textContent).toContain(app.translator.trans('core.lib.resource.bulk.delete_result', { count: 2 }, true));
  });

  it.each([
    [false, true],
    ['1', '1'],
  ])('with deletion as the default (%j, %j), say that the posts are deleted too', (anonymization, deletion) => {
    app.data.settings = setting('deletion', anonymization, deletion) as any;

    expect(sentences(rowDialog())).toEqual([DELETED, POSTS_DELETED, IRREVERSIBLE]);
    expect(sentences(bulkDialog(), 2)).toEqual([POSTS_DELETED, IRREVERSIBLE]);
    expect(sentences(bulkDialog(), 1)).toEqual([IRREVERSIBLE]);
    expect(title(bulkDialog())).not.toBe(anonymizeTitle(2));
  });

  it.each([
    ['anonymization', false, true],
    ['anonymization', '0', '1'],
    ['anonymization', '', '1'],
    ['deletion', true, false],
    ['deletion', '1', '0'],
    ['deletion', '1', ''],
  ])('with %s as the default but not enabled (%j, %j), only say that the user cannot be deleted', (mode, anonymization, deletion) => {
    app.data.settings = setting(mode, anonymization, deletion) as any;

    expect(sentences(rowDialog())).toEqual([NOT_ENABLED]);
    expect(submit(rowDialog())).toEqual([]);
    expect(rowDialog()).toHaveElement('.ResourceDeleteModal-cancel');
    expect(title(rowDialog())).toBe(notAvailableTitle());
    expect(sentences(bulkDialog(), 2)).toEqual([NOT_ENABLED]);
    expect(submit(bulkDialog())).toEqual([]);
    expect(title(bulkDialog())).toBe(notAvailableTitle());
  });

  it('with the default not enabled, leave the other actions on users alone', () => {
    app.data.settings = setting('deletion', '1', '0') as any;

    const dialog = bulkDialog('users', { key: 'suspend', label: 'Suspend', confirmTitle: 'Suspend them?' });

    expect(title(dialog)).toBe('Suspend them?');
    expect(submit(dialog)).toEqual(['Suspend']);
  });

  it('follow a setting saved since the page was loaded, and its undoing when saving fails', async () => {
    app.data.settings = setting('anonymization', '1', '0') as any;

    app.request = jest.fn(() => Promise.resolve()) as any;
    await saveSettings({ 'flarum-gdpr.default-erasure': 'deletion', 'flarum-gdpr.allow-deletion': true });

    expect(sentences(rowDialog())).toEqual([DELETED, POSTS_DELETED, IRREVERSIBLE]);

    app.request = jest.fn(() => Promise.reject(new Error('500'))) as any;
    await saveSettings({ 'flarum-gdpr.allow-deletion': false }).catch(() => {});

    expect(sentences(rowDialog())).toEqual([DELETED, POSTS_DELETED, IRREVERSIBLE]);
    expect(sentences(bulkDialog(), 2)).toEqual([POSTS_DELETED, IRREVERSIBLE]);
  });

  it('leave those of other types alone', () => {
    app.data.settings = setting('anonymization', '1', '0') as any;

    expect(sentences(rowDialog('groups'))).toEqual([DELETED, IRREVERSIBLE]);
    expect(title(rowDialog('groups'))).not.toBe(anonymizeTitle(1));
    expect(submit(rowDialog('groups'))).toEqual([deleteLabel()]);
    expect(sentences(bulkDialog('groups'))).toEqual([IRREVERSIBLE]);
    expect(title(bulkDialog('groups'))).not.toBe(anonymizeTitle(2));

    app.data.settings = setting('anonymization', '0', '0') as any;

    expect(title(rowDialog('groups'))).not.toBe(notAvailableTitle());
    expect(title(bulkDialog('groups'))).not.toBe(notAvailableTitle());
    expect(submit(rowDialog('groups'))).toHaveLength(1);
    expect(submit(bulkDialog('groups'))).toHaveLength(1);
  });
});
