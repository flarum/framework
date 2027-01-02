import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import BulkResultModal from 'flarum/admin/components/resource/BulkResultModal';
import ResourceActionModal from 'flarum/admin/components/resource/ResourceActionModal';
import ResourceDeleteModal from 'flarum/admin/components/resource/ResourceDeleteModal';
import type { ResourceAction } from 'flarum/common/resource/actions';
import type ResourceDefinition from 'flarum/common/resource/ResourceDefinition';
import flatten from 'flat';
import { readFileSync } from 'fs';
import jsYaml from 'js-yaml';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import '../../../src/admin';

const testDir = dirname(fileURLToPath(import.meta.url));
const coreJsDir = resolve(testDir, '../../../../../../framework/core/js');

const ANONYMIZE_TITLE = 'flarum-gdpr.admin.userlist.delete.anonymization_confirmation_title';
const ANONYMIZED = 'flarum-gdpr.admin.userlist.delete.anonymization_confirmation';
const DELETED = 'core.admin.resource.delete.confirmation';
const POSTS_KEPT = 'core.admin.users.delete_confirmation';
const POSTS_DELETED = 'flarum-gdpr.admin.userlist.delete.deletion_confirmation';
const NOT_ENABLED_TITLE = 'flarum-gdpr.admin.userlist.delete.default_not_enabled_title';
const NOT_ENABLED = 'flarum-gdpr.admin.userlist.delete.default_not_enabled';
const IRREVERSIBLE = 'core.lib.resource.bulk.delete_confirmation';

const definitions: Record<string, ResourceDefinition> = {};

beforeAll(async () => {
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

  for (const type of ['users', 'groups']) {
    const attributes = { schemaVersion: 1, rowAbilities: { delete: 'canDelete' } };

    app.request = () => Promise.resolve({ data: { type: 'resource-schemas', id: type, attributes } }) as any;
    definitions[type] = await app.resources.get(type).load();
  }
});

function useSettings(defaultMode: string, anonymization: unknown, deletion: unknown) {
  app.data.settings = {
    'flarum-gdpr.default-erasure': defaultMode,
    'flarum-gdpr.allow-anonymization': anonymization,
    'flarum-gdpr.allow-deletion': deletion,
  } as any;
}

function record(type: string, id: string) {
  return app.store.pushObject({ type, id, attributes: { displayName: 'Toby', nameSingular: 'Toby', canDelete: true } } as any)!;
}

const modalAttrs = { state: {}, animateShow: () => {}, animateHide: () => {} };

function rowDialog(type = 'users') {
  return mq(ResourceDeleteModal as any, { ...modalAttrs, definition: definitions[type], model: record(type, '7') });
}

function bulkDialog(type = 'users', action: ResourceAction = definitions[type].resourceActions().get('delete')) {
  return mq(ResourceActionModal as any, {
    ...modalAttrs,
    definition: definitions[type],
    action,
    models: [record(type, '7'), record(type, '8')],
    context: {},
  });
}

/** Which of the texts above the dialog has, each as often as it is there. */
function texts(dialog: any, count: number): string[] {
  return [ANONYMIZE_TITLE, ANONYMIZED, DELETED, POSTS_KEPT, POSTS_DELETED, NOT_ENABLED_TITLE, NOT_ENABLED, IRREVERSIBLE].flatMap((key) => {
    const times = dialog.rootEl.textContent.split(app.translator.trans(key, { name: 'Toby', count }, true)).length - 1;

    return Array(times).fill(key);
  });
}

const submit = (dialog: any) => dialog.find('.Button[type=submit]').map((button: HTMLElement) => button.textContent);
const anonymizeLabel = () => app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymize_button', {}, true);
const deleteLabel = () => app.translator.trans('core.lib.resource.bulk.delete_label', {}, true);

describe('the delete dialogs of the user list', () => {
  it('with anonymization as the default, say that the user is anonymized and the posts stay', () => {
    useSettings('anonymization', true, false);

    expect(texts(rowDialog(), 1)).toEqual([ANONYMIZE_TITLE, ANONYMIZED, POSTS_KEPT, IRREVERSIBLE]);
    expect(submit(rowDialog())).toEqual([anonymizeLabel()]);
    expect(texts(bulkDialog(), 2)).toEqual([ANONYMIZE_TITLE, POSTS_KEPT, IRREVERSIBLE]);
    expect(submit(bulkDialog())).toEqual([anonymizeLabel()]);
  });

  it('with anonymization as the default, do not call the result a deletion', () => {
    useSettings('anonymization', '1', '0');

    const { users } = definitions;
    const summary = { ok: [record('users', '7')], failed: [], skipped: [] };
    const result = mq(BulkResultModal as any, { ...modalAttrs, definition: users, action: users.resourceActions().get('delete'), summary });

    expect(result.first('.App-titleControl').textContent).toBe(anonymizeLabel());
    expect(result.rootEl.textContent).toContain(app.translator.trans('core.lib.resource.bulk.result_processed', { count: 1 }, true));
  });

  it('with deletion as the default, say that the posts are deleted too', () => {
    useSettings('deletion', '1', '1');

    expect(texts(rowDialog(), 1)).toEqual([DELETED, POSTS_DELETED, IRREVERSIBLE]);
    expect(submit(rowDialog())).toEqual([deleteLabel()]);
    expect(texts(bulkDialog(), 2)).toEqual([POSTS_DELETED, IRREVERSIBLE]);
    expect(submit(bulkDialog())).toEqual([deleteLabel()]);
  });

  it.each([
    ['anonymization', '0', '1'],
    ['anonymization', false, true],
    ['deletion', '1', ''],
  ])('with %s as the default but not enabled (%j, %j), only say that the user cannot be deleted', (mode, anonymization, deletion) => {
    useSettings(mode, anonymization, deletion);

    expect(texts(rowDialog(), 1)).toEqual([NOT_ENABLED_TITLE, NOT_ENABLED]);
    expect(submit(rowDialog())).toEqual([]);
    expect(texts(bulkDialog(), 2)).toEqual([NOT_ENABLED_TITLE, NOT_ENABLED]);
    expect(submit(bulkDialog())).toEqual([]);
  });

  it('with the default not enabled, leave the other actions on users alone', () => {
    useSettings('deletion', '1', '0');

    expect(submit(bulkDialog('users', { key: 'suspend', label: 'Suspend' }))).toEqual(['Suspend']);
  });

  it.each(['1', '0'])('leave those of other types alone (anonymization: %j)', (anonymization) => {
    useSettings('anonymization', anonymization, '0');

    expect(texts(rowDialog('groups'), 1)).toEqual([DELETED, IRREVERSIBLE]);
    expect(submit(rowDialog('groups'))).toEqual([deleteLabel()]);
    expect(texts(bulkDialog('groups'), 2)).toEqual([IRREVERSIBLE]);
    expect(submit(bulkDialog('groups'))).toEqual([deleteLabel()]);
  });
});
