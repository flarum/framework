import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import BasicsPage from '../../../../src/admin/components/BasicsPage';
import DashboardPage from '../../../../src/admin/components/DashboardPage';
import ExtensionPage from '../../../../src/admin/components/ExtensionPage';
import { app } from '../../../../src/admin';
import { streamingCheck } from '../../../../src/admin/utils/streamingCheck';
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

beforeEach(() => {
  streamingCheck.status = 'streamed';
  streamingCheck.verdict = 'streamed';
  app.data.securityAdvisories = [advisory('a', 'flarum/core'), advisory('b', 'acme/foo', { link: null, severity: 'unheard-of' })];
});

describe('security advisories', () => {
  test('the dashboard lists them with the name of each package', () => {
    const items = mq(DashboardPage).find('.SecurityAdvisoriesWidget li');

    expect(items.map((item: Element) => item.textContent)).toEqual([expect.stringMatching(/^Flarum: Title of a \(/), 'Foo: Title of b']);
    expect(items[0].querySelector('a')!.getAttribute('href')).toBe('https://example.com/a');
    expect(items[1].querySelector('a')).toBeFalsy();
  });

  test('the dashboard shows nothing without any', () => {
    app.data.securityAdvisories = [];

    expect(mq(DashboardPage)).not.toHaveElement('.SecurityAdvisoriesWidget');
  });

  test('an extension page shows its own only', () => {
    const foo = mq(ExtensionPage, { id: 'acme-foo' });

    expect(foo.find('.SecurityAdvisoryList li').length).toBe(1);
    expect(foo).toContainRaw('Title of b');
    expect(mq(ExtensionPage, { id: 'acme-bar' })).not.toHaveElement('.SecurityAdvisoryList');
  });

  test('checking by hand updates them', async () => {
    const original = app.request;
    app.request = jest.fn(async () => ({ advisories: [advisory('c', 'acme/bar')] })) as any;

    const setting = app.registry.getSettings('core-basics')!.filter((entry) => typeof entry === 'function');
    const page = mq(BasicsPage, { tab: 'extensions' } as any);
    const button = page.find('.Form-row .Button').at(-1) as HTMLElement;

    expect(setting.length).toBeGreaterThan(0);
    button.click();
    await new Promise((resolve) => setTimeout(resolve));
    page.redraw();

    expect(app.data.securityAdvisories.map(({ id }) => id)).toEqual(['c']);
    expect(page.first('.BasicsPage-advisoriesSyncMessage').textContent).not.toBe('');
    app.request = original;
  });

  test('a failed check says so once, and keeps what was found before', async () => {
    const original = app.request;
    app.request = jest.fn(async () => {
      throw new Error();
    }) as any;

    const page = mq(BasicsPage, { tab: 'extensions' } as any);
    (page.find('.Form-row .Button').at(-1) as HTMLElement).click();
    await new Promise((resolve) => setTimeout(resolve));
    page.redraw();

    expect(page.first('.BasicsPage-advisoriesSyncMessage').textContent).toMatch(/Failed|sync_error/);
    expect((app.request as jest.Mock).mock.calls[0][0]).toHaveProperty('errorHandler');
    expect(app.data.securityAdvisories).toHaveLength(2);
    app.request = original;
  });
});
