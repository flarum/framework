import { jest } from '@jest/globals';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import AccessTokenListPage from '../../../../src/admin/components/AccessTokenListPage';
import AccessTokensDefinition from '../../../../src/admin/resource/definitions/AccessTokensDefinition';
import AccessTokenRevokeModal from '../../../../src/admin/components/AccessTokenRevokeModal';
import AdminNav from '../../../../src/admin/components/AdminNav';
import ResourceActionModal from '../../../../src/admin/components/resource/ResourceActionModal';
import type AccessToken from '../../../../src/common/models/AccessToken';
import ViewPreferences, { type SavedView } from '../../../../src/common/resource/ViewPreferences';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import { bootAdmin, flush, modalAttrs, modalClass, renderPage, schemaDocument } from '../../../unit/common/resource/fixtures';
import accessTokensDescriptor from '../../../fixtures/descriptors/access-tokens.json';

const text = (key: string, parameters = {}) => app.translator.trans(`core.admin.access_tokens.${key}`, parameters, true);

describe('AccessTokenListPage', () => {
  let find: jest.Mock<any>;
  let tokens: AccessToken[];

  function token(id: string, attributes: Record<string, unknown>, userId: string = '2'): AccessToken {
    return app.store.pushObject<AccessToken>({
      type: 'access-tokens',
      id,
      attributes: {
        type: 'session',
        lastActivityAt: '2026-01-02T00:00:00Z',
        lastIpAddress: '127.0.0.1',
        device: 'Chrome on Mac',
        isCurrent: false,
        canDelete: true,
        ...attributes,
      },
      relationships: { user: { data: { type: 'users', id: userId } } },
    } as any)!;
  }

  function requests(): any[] {
    return find.mock.calls.filter(([type]) => type === 'access-tokens').map(([, params]) => params);
  }

  function lastModal(): [unknown, any] {
    return (app.modal.show as jest.Mock<any>).mock.calls.at(-1) as [unknown, any];
  }

  const rendered = async () => (await renderPage(AccessTokenListPage)).out;

  beforeAll(() => {
    bootAdmin();
    app.store.pushObject({ type: 'users', id: '2', attributes: { username: 'normal', slug: 'normal' } } as any);
  });

  beforeEach(() => {
    clearDescriptorCache();
    ViewPreferences.clear();
    window.localStorage.clear();
    window.history.replaceState(null, '', '/admin#/access-tokens');

    app.session.user!.pushAttributes({ isAdmin: true });
    app.request = jest.fn(() => Promise.resolve(schemaDocument(accessTokensDescriptor as ResourceDescriptor, 'access-tokens'))) as any;

    tokens = [
      token('1', { isCurrent: true }, '1'),
      token('2', { type: 'developer', title: 'Backup script', lastActivityAt: null }),
      token('3', { type: 'session_remember' }),
    ];

    const realFind = app.store.find.bind(app.store) as any;
    find = jest.fn((type: string, ...args: any[]) =>
      type === 'access-tokens' ? Promise.resolve(Object.assign([...tokens], { payload: { data: [], links: {} } })) : realFind(type, ...args)
    );
    jest.spyOn(app.store, 'find').mockImplementation(find as any);
    app.modal.show = jest.fn() as any;
    app.alerts.show = jest.fn() as any;
  });

  afterEach(() => jest.restoreAllMocks());

  test('it is a core route linked in the nav', () => {
    expect(app.routes.accessTokens).toMatchObject({ path: '/access-tokens', component: AccessTokenListPage });
    expect(new AdminNav().items().has('accessTokens')).toBe(true);
  });

  test.each<[string, SavedView | null, string, Record<string, unknown>]>([
    ['the last activity by default', null, '', { sort: '-lastActivityAt' }],
    ['the last activity with a saved filter', { filter: { type: 'developer' } }, '', { sort: '-lastActivityAt', filter: { type: 'developer' } }],
    ['the saved sort', { sort: 'createdAt' }, '', { sort: 'createdAt' }],
    ['the sort in the URL', null, '?sort=createdAt', { sort: 'createdAt' }],
  ])('it loads the tokens with their users, sorted by %s', async (_, saved, query, params) => {
    if (saved) ViewPreferences.save('access-tokens', saved);
    window.history.replaceState(null, '', `/admin#/access-tokens${query}`);

    await rendered();

    expect(requests()[0]).toMatchObject({ include: 'user', ...params });
  });

  test('a row shows whose token it is, its type and its last use, never the token', async () => {
    const out = await rendered();

    expect(out.find('th[data-column-name]').map((header: Element) => header.getAttribute('data-column-name'))).toEqual([
      'user',
      'type',
      'title',
      'device',
      'lastIpAddress',
      'createdAt',
      'lastActivityAt',
      'actions',
    ]);
    expect(out).toHaveElement('tr[data-id="2"] a.AccessTokenList-user[href$="/u/normal"]');
    expect(out).toHaveElement('tr[data-id="2"] .AccessTokenList-never');
    expect(out.first('tr[data-id="2"] .AccessTokenList-type').textContent).toBe(text('types.developer'));
    expect(out).toHaveElement('tr[data-id="3"] .IPAddress');
    expect(out).toHaveElement('tr[data-id="3"] time[data-humantime]');
  });

  test('revoking a token names it and its user, then reloads the list with a notice', async () => {
    const out = await rendered();

    out.click('tr[data-id="2"] .ResourceTable-revoke');

    const [modal, attrs] = lastModal();
    const dialog = mq(AccessTokenRevokeModal, modalAttrs(attrs) as any);

    expect(await modalClass(modal)).toBe(AccessTokenRevokeModal);
    expect(dialog.first('.Modal-body').textContent).toBe(text('revoke.confirmation', { name: 'Backup script', username: 'normal' }));

    attrs.ondeleted(attrs.model);

    expect(app.alerts.show).toHaveBeenCalled();
    expect(requests()).toHaveLength(2);
  });

  test('a session is named by its type and device', () => {
    expect(new AccessTokensDefinition().recordLabel(tokens[2])).toBe(`${text('types.session_remember')} (Chrome on Mac)`);
  });

  test('the current session is marked and cannot be revoked, alone or with the selection', async () => {
    const out = await rendered();

    expect(out).toHaveElement('tr[data-id="1"] .AccessTokenList-current');
    expect(out).not.toHaveElement('tr[data-id="1"] .ResourceTable-rowMenu');

    out.first('.ResourceTable-selectAll').checked = true;
    out.trigger('.ResourceTable-selectAll', 'change');
    out.click('.ResourceTable-batchBar .ResourceTable-bulkRevoke');

    const request = jest.fn((_options: any) => Promise.resolve());
    app.request = request as any;

    const dialog = mq(ResourceActionModal, modalAttrs(lastModal()[1]) as any);

    expect(dialog.first('.ResourceActionModal-confirmation').textContent).toBe(text('revoke.bulk_confirmation', { count: 2 }));

    dialog.trigger('form', 'submit', {} as Event);
    await flush();

    expect(request.mock.calls.map(([{ method, url }]) => `${method} ${url}`)).toEqual([
      'DELETE https://example.test/api/access-tokens/2',
      'DELETE https://example.test/api/access-tokens/3',
    ]);
  });

  test('the type filter has readable labels', async () => {
    const { input } = (await new AccessTokensDefinition().load()).filters().get('type');

    expect((input as any).choices).toEqual(['developer', 'session_remember', 'session'].map((type) => [type, text(`types.${type}`)]));
  });

  test('tokens cannot be created here, and only an admin can export them', async () => {
    const out = await rendered();

    expect(out).not.toHaveElement('.ResourceTable-create');
    expect(out).toHaveElement('.ResourceTable-export');

    app.session.user!.pushAttributes({ isAdmin: false });

    expect(await rendered()).not.toHaveElement('.ResourceTable-export');
  });
});
