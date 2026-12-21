import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import GeneralSearchSource from '../../../../src/admin/components/GeneralSearchSource';
import ExtensionPage from '../../../../src/admin/components/ExtensionPage';
import Admin from '../../../../src/common/extenders/Admin';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';

const extension = (id: string) => ({
  id,
  version: '1.0.0',
  description: '',
  icon: { name: 'fas fa-cog' },
  links: {},
  extra: { 'flarum-extension': { title: id } },
});

const newPage = (id: string) => {
  const page = new ExtensionPage();
  page.extension = app.data.extensions[id];

  return page;
};

beforeAll(() => {
  bootstrapAdmin({
    extensions: {
      'acme-when': extension('acme-when'),
      'acme-when-tabs': extension('acme-when-tabs'),
    },
    settings: {
      extensions_enabled: JSON.stringify(['acme-when', 'acme-when-tabs']),
      'acme-when.exclude': '',
      'acme-when.minimum': '5',
      'acme-when-tabs.driver': 'log',
    },
    dbDriver: 'sqlite',
  });

  new Admin('acme-when')
    .setting(() => ({ setting: 'acme-when.exclude', type: 'switch', label: 'Leave things out' }), 20)
    .setting(
      () => ({
        setting: 'acme-when.minimum',
        type: 'number',
        label: 'Minimum things',
        visibleWhen: (page) => !page.setting('acme-when.exclude')(),
      }),
      10
    )
    .setting(
      () => ({
        setting: 'acme-when.advanced_option',
        type: 'text',
        label: 'Advanced option',
        visibleWhen: (page) => page.setting('acme-when.mode')() === 'advanced',
      }),
      5
    )
    // Read by the setting above before it renders; nothing saved, no backend default.
    .setting(() => ({ setting: 'acme-when.mode', type: 'select', label: 'Mode', options: { simple: 'Simple', advanced: 'Advanced' }, default: 'simple' }), 4)
    .extend(app, { name: 'acme-when', exports: {} });

  new Admin('acme-when-tabs')
    .tab(() => ({ id: 'general', label: 'General' }), 20)
    .tab(() => ({ id: 'smtp', label: 'SMTP' }), 10)
    .section(() => ({ id: 'driver', label: 'Driver' }))
    // Above the driver section, so emptying it would shift the driver's place.
    .section(() => ({ id: 'smtp', label: 'SMTP server', tab: 'general' }), 10)
    .section(() => ({ id: 'smtp-advanced', label: 'SMTP advanced', tab: 'smtp' }))
    .setting(() => ({ setting: 'acme-when-tabs.driver', type: 'text', label: 'Driver', section: 'driver' }))
    .setting(() => ({ setting: 'acme-when-tabs.host', type: 'text', label: 'SMTP host', section: 'smtp', visibleWhen: (page) => page.setting('acme-when-tabs.driver')() === 'smtp' }))
    .setting(() => ({ setting: 'acme-when-tabs.port', type: 'text', label: 'SMTP port', section: 'smtp-advanced', visibleWhen: (page) => page.setting('acme-when-tabs.driver')() === 'smtp' }))
    .extend(app, { name: 'acme-when-tabs', exports: {} });

  app.boot();
});

describe('a setting with visibleWhen', () => {
  test('is shown while its condition holds', () => {
    expect(mq(ExtensionPage, { id: 'acme-when' })).toContainRaw('Minimum things');
  });

  test("is hidden as soon as the page's unsaved value changes, and comes back", () => {
    const page = newPage('acme-when');
    const out = mq({ view: () => page.settingsForm(null) });

    expect(out).toContainRaw('Minimum things');

    page.setting('acme-when.exclude')('1');
    out.redraw();
    expect(out).not.toContainRaw('Minimum things');
    expect(out).toContainRaw('Leave things out');

    page.setting('acme-when.exclude')('');
    out.redraw();
    expect(out).toContainRaw('Minimum things');
  });

  test('is still offered by Reset settings while hidden', () => {
    const page = newPage('acme-when');
    page.setting('acme-when.exclude')('1');

    const show = jest.spyOn(app.modal, 'show').mockImplementation(() => {});
    mq({ view: () => page.settingsFormControls().toArray() }).click('.Button--danger');

    const { settings } = show.mock.calls[0][1] as { settings: { key: string }[] };
    expect(settings.map((s) => s.key)).toContain('acme-when.minimum');
    show.mockRestore();
  });

  test('is still found by admin search while hidden by the saved values', async () => {
    app.data.settings['acme-when.exclude'] = '1';
    const source = new GeneralSearchSource();
    await source.search('minimum things', 10);
    app.data.settings['acme-when.exclude'] = '';

    expect((source['results'].get('minimum things') ?? []).map((r) => r.id)).toContain('acme-when-acme-when.minimum');
  });

  test("reading another setting before it renders keeps that setting's registered default", () => {
    const page = newPage('acme-when');
    const out = mq({ view: () => page.settingsForm(null) });

    expect(page.setting('acme-when.mode')()).toBe('simple');
    expect(out).not.toContainRaw('Advanced option');
  });

  test('a hidden keyed setting renders alongside keyed siblings', () => {
    const page = newPage('acme-when');
    const render = () =>
      ['hidden', 'shown'].map((key) =>
        page.buildSettingComponent({ setting: `acme-when.${key}`, type: 'text', label: `Label ${key}`, key, visibleWhen: () => key === 'shown' } as any)
      );

    let out: any;
    expect(() => (out = mq({ view: render }))).not.toThrow();
    expect(out).toContainRaw('Label shown');
  });

  test('replaceSetting() keeps visibleWhen unless the replacement sets its own', () => {
    app.registry.for('acme-when').setSetting('acme-when.minimum', () => ({ setting: 'acme-when.minimum', type: 'number', label: 'Minimum things, renamed' }));
    const page = newPage('acme-when');
    page.setting('acme-when.exclude')('1');

    expect(mq({ view: () => page.settingsForm(null) })).not.toContainRaw('Minimum things, renamed');
  });
});

describe('sections and tabs whose settings are all hidden', () => {
  test('sections are left out, and come back when a setting in them is shown', () => {
    const page = newPage('acme-when-tabs');
    const out = mq({ view: () => page.settingsForm('general') });

    expect(out).not.toContainRaw('SMTP server');

    page.setting('acme-when-tabs.driver')('smtp');
    out.redraw();

    expect(out).toContainRaw('SMTP server');
    expect(out).toContainRaw('SMTP host');
  });

  test('a change to a setting that is then hidden still marks its tab', () => {
    const page = newPage('acme-when-tabs');
    page.setting('acme-when-tabs.driver')('smtp');
    page.setting('acme-when-tabs.port')('2525');
    page.setting('acme-when-tabs.driver')('log');

    expect([...page.unsavedTabs()]).toContain('smtp');
  });

  test('a section that empties keeps the sections after it in place', () => {
    const page = newPage('acme-when-tabs');
    page.setting('acme-when-tabs.driver')('smtp');
    const out = mq({ view: () => page.settingsForm('general') });
    const driverInput = out.first('#acme-when-tabs-section-driver input');

    page.setting('acme-when-tabs.driver')('log');
    out.redraw();

    expect(out).not.toContainRaw('SMTP server');
    expect(out.first('#acme-when-tabs-section-driver input')).toBe(driverInput);
  });

  test('a tab whose settings are all hidden is kept, with its Save and Reset', () => {
    const page = newPage('acme-when-tabs');

    expect(page.pageTabItems().toArray().map((t) => t.id)).toEqual(['general', 'smtp']);
    expect(mq({ view: () => page.settingsForm('smtp') })).toHaveElement('.Form-controls');
  });
});

test('a subclass can read a setting in a field initializer', () => {
  class FieldPage extends ExtensionPage {
    mode = this.setting('acme-when.unsaved_mode');
  }

  expect(() => new FieldPage()).not.toThrow();
});
