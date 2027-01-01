import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import BasicsPage from '../../../../src/admin/components/BasicsPage';
import DashboardPage from '../../../../src/admin/components/DashboardPage';
import ExtensionPage from '../../../../src/admin/components/ExtensionPage';
import { app } from '../../../../src/admin';
import { streamingCheck } from '../../../../src/admin/utils/streamingCheck';
import extractText from '../../../../src/common/utils/extractText';
import mq from 'mithril-query';

const extension = (name: string, title: string) => ({
  id: name.replace('/', '-'),
  name,
  version: '1.0.0',
  links: {},
  extra: { 'flarum-extension': { title } },
});

const advisory = (id: string, name: string, attrs = {}) => ({
  id,
  package: name,
  title: `Title of ${id}`,
  link: `https://example.com/${id}`,
  severity: 'high',
  affectedVersions: '<2',
  ...attrs,
});

beforeAll(() => {
  bootstrapAdmin({
    extensions: { 'acme-foo': extension('acme/foo', 'Foo'), 'acme-bar': extension('acme/bar', 'Bar') },
    settings: { extensions_enabled: '[]' },
    dbDriver: 'sqlite',
  });
  app.boot();
  BasicsPage.register();
});

const check = async () => {
  const page = mq(BasicsPage, { tab: 'extensions' } as any);

  (page.first('.SecurityAdvisoriesCheck .Button') as HTMLElement).click();
  await new Promise((resolve) => setTimeout(resolve));
  page.redraw();

  return page;
};

beforeEach(() => {
  streamingCheck.status = 'streamed';
  streamingCheck.verdict = 'streamed';
  app.data.securityAdvisories = {
    checkedAt: '2027-01-01T00:00:00+00:00',
    advisories: [advisory('a', 'flarum/core'), advisory('b', 'acme/foo', { link: null, severity: null })],
    unchecked: [],
  };
});

afterEach(() => jest.restoreAllMocks());

describe('security advisories', () => {
  test('the dashboard lists them with the name of each package', () => {
    const items = mq(DashboardPage).find('.SecurityAdvisoriesWidget li');

    expect(items.map((item: Element) => item.textContent)).toEqual([expect.stringMatching(/^Flarum: Title of a \(/), 'Foo: Title of b']);
    expect(items[0].querySelector('a')!.getAttribute('href')).toBe('https://example.com/a');
    expect(items[1].querySelector('a')).toBeFalsy();
  });

  test('the dashboard shows nothing without any', () => {
    app.data.securityAdvisories.advisories = [];

    expect(mq(DashboardPage)).not.toHaveElement('.SecurityAdvisoriesWidget');
  });

  test('an extension page shows its own only', () => {
    const foo = mq(ExtensionPage, { id: 'acme-foo' });

    expect(foo.find('.SecurityAdvisoryList li').length).toBe(1);
    expect(foo).toContainRaw('Title of b');
    expect(mq(ExtensionPage, { id: 'acme-bar' })).not.toHaveElement('.SecurityAdvisoryList');
  });

  test('the settings page tells what was not checked', () => {
    const page = mq(BasicsPage, { tab: 'extensions' } as any);

    expect(page).not.toContainRaw('security_advisories_unchecked');

    app.data.securityAdvisories.unchecked = ['acme/bar', 'acme/gone'];
    page.redraw();

    expect(page.first('.SecurityAdvisoriesCheck').textContent).toMatch(/unchecked|Bar, acme\/gone/);

    app.data.securityAdvisories.checkedAt = null;
    page.redraw();

    expect(page.first('.SecurityAdvisoriesCheck').textContent).toMatch(/never_checked|Not checked yet/);
  });

  test('checking by hand updates them', async () => {
    const status = { checkedAt: '2027-01-02T00:00:00+00:00', advisories: [advisory('c', 'acme/bar')], unchecked: [] };
    const request = jest.spyOn(app, 'request').mockResolvedValue(status);
    const page = await check();

    expect(request).toHaveBeenCalledWith(expect.objectContaining({ method: 'POST', url: expect.stringMatching(/\/extensions\/advisories\/sync$/) }));
    expect(app.data.securityAdvisories).toEqual(status);
    expect(page.first('.SecurityAdvisoriesCheck-message').textContent).toMatch(/sync_success|1 security advisory/);
  });

  test('a failed check keeps what was found before', async () => {
    const before = app.data.securityAdvisories;
    jest.spyOn(app, 'request').mockRejectedValue(new Error());
    const page = await check();

    expect(app.data.securityAdvisories).toBe(before);
    expect(page.first('.SecurityAdvisoriesCheck-message').textContent).toMatch(/sync_error|Failed/);
  });

  test('admin search finds the setting', () => {
    const setting = app.registry.getSettings('core-basics')!.find((entry) => entry.setting === 'security-advisories');

    expect(extractText((setting as any).label)).toMatch(/security_advisories_heading|Security Advisories/);
  });
});
