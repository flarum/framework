import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import AppearancePage from '../../../../src/admin/components/AppearancePage';
import AdvancedPage from '../../../../src/admin/components/AdvancedPage';
import BasicsPage from '../../../../src/admin/components/BasicsPage';
import GeneralSearchSource from '../../../../src/admin/components/GeneralSearchSource';
import FormSection from '../../../../src/admin/components/FormSection';
import { extend } from '../../../../src/common/extend';
import type ItemList from '../../../../src/common/utils/ItemList';
import type Mithril from 'mithril';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';
import { jest } from '@jest/globals';

beforeAll(() => bootstrapAdmin());

/**
 * Core settings pages are split into tabs, while the ItemLists and registry they
 * are built from stay the extension points they were. Additions that don't name
 * a tab or section are shown next to the item before them.
 */
describe('core admin pages in tabs', () => {
  beforeAll(() => {
    app.data.slugDrivers = { 'Flarum\\User\\User': ['default', 'id'] };
    app.boot();

    extend(AppearancePage.prototype, 'themeOptionItems', function (items: ItemList<Mithril.Children>) {
      items.add('acme-before', <div className="acme-before" />, 110);
      items.add('acme-after', <div className="acme-after" />, 90);
    });

    extend(AppearancePage.prototype, 'brandingItems', function (items: ItemList<Mithril.Children>) {
      items.add('acme-near-logos', <div className="acme-near-logos" />, 84.5);
      items.add('acme-after-splash', <div className="acme-after-splash" />, 82.5);
      items.add('acme-last', <div className="acme-last" />, -200);
      items.add('acme-near-css', <div className="acme-near-css" />, 55);
    });

    extend(AdvancedPage.prototype, 'sectionItems', function (items: ItemList<Mithril.Children>) {
      items.add('acme', <FormSection label="Acme">acme body</FormSection>, 50);
    });

    app.registry
      .for('core-basics')
      .registerSetting({ type: 'text', setting: 'acme_unsectioned', label: 'Acme unsectioned' })
      .registerSetting({ type: 'text', setting: 'acme_tagline', label: 'Acme tagline', section: 'forum' });
  });

  const tabIds = (page: any) => Array.from(page.rootEl.querySelectorAll('.Tabs-tab')).map((tab: any) => tab.getAttribute('data-tab'));

  test('the pages have their tabs', () => {
    expect(tabIds(mq(AppearancePage))).toEqual(['theme-options', 'colors', 'color-schemes', 'logos', 'custom-code']);
    expect(tabIds(mq(AdvancedPage))).toEqual(['search', 'maintenance', 'fontawesome', 'queue', 'sessions']);
    expect(tabIds(mq(BasicsPage))).toEqual(expect.arrayContaining(['forum', 'home', 'urls', 'extensions']));
  });

  test("the page's items are built once per redraw", () => {
    let built = 0;
    class Counted extends AdvancedPage {
      sectionItems() {
        built++;
        return super.sectionItems();
      }
    }

    const page = mq(Counted);
    built = 0;
    page.redraw();

    expect(built).toBe(1);
  });

  test("a tab's URL keeps the page's params, without the key of a forced link", () => {
    const param = jest.spyOn(m.route, 'param').mockReturnValue({ key: 1, modal: 'x', tab: 'search' } as any);
    const page = new AdvancedPage();
    page.attrs = { routeName: 'advanced' };

    expect(page.pageTabUrl('queue')).toBe(app.route('advanced', { modal: 'x', tab: 'queue' }));

    param.mockRestore();
  });

  test('a tab with nothing in it is left out', () => {
    class WithoutQueue extends AdvancedPage {
      sectionItems() {
        const items = super.sectionItems();
        items.remove('queue');
        return items;
      }
    }

    expect(tabIds(mq(WithoutQueue))).toEqual(['search', 'maintenance', 'fontawesome', 'sessions']);
  });

  test('an extension can give its section a tab of its own', () => {
    class WithTab extends AdvancedPage {
      settingsTabs() {
        return [...super.settingsTabs(), { id: 'acme', label: 'Acme', items: ['acme'] }];
      }
    }

    expect(mq(WithTab, { tab: 'acme' }).rootEl.textContent).toContain('acme body');
    expect(mq(WithTab, { tab: 'sessions' }).rootEl.textContent).not.toContain('acme body');
  });

  test('extensions can add options before and after the phone logo on Theme Options', () => {
    const options = mq(AppearancePage, { tab: 'theme-options' });

    expect(options).toHaveElement('.AdminPage-ungrouped .acme-before');
    expect(options).toHaveElement('#appearance-theme-options .acme-after');
    expect(mq(AppearancePage, { tab: 'colors' })).not.toHaveElement('.acme-before, .acme-after');
  });

  test('items other extensions add to brandingItems land on the tab of their neighbour', () => {
    const logos = mq(AppearancePage, { tab: 'logos' });

    expect(logos).toHaveElement('#appearance-logos .acme-near-logos');
    expect(logos).toHaveElement('#appearance-logos input[type="number"][min="20"][max="100"]');
    expect(logos).toHaveElement('#appearance-logos .acme-after-splash');

    const code = mq(AppearancePage, { tab: 'custom-code' });

    expect(code).toHaveElement('#appearance-custom-code .acme-near-css');
    expect(code).toHaveElement('#appearance-custom-code .acme-last');
  });

  test('Basics shows a setting another extension placed in one of its sections', () => {
    const page = mq(BasicsPage);

    expect(page.first('#core-basics-section-forum').textContent).toContain('Acme tagline');
  });

  test('a setting registered on Basics without a section joins the section shown before it', () => {
    const page = mq(BasicsPage, { tab: 'home' });
    const location = app.registry.getSettingLocation('core-basics', { setting: 'acme_unsectioned' } as any);

    expect(location.section?.id).toBe('home');
    expect(location.tab?.id).toBe('home');
    expect(page.first('#core-basics-section-home').textContent).toContain('Acme unsectioned');
  });

  test('FormSections added by extensions keep their heading, on the tab of the section before them', () => {
    const page = mq(AdvancedPage, { tab: 'sessions' });
    const titles = page.find('.FormSection.SettingsSection .SettingsSection-title').map((el: Element) => el.textContent);

    expect(titles).toEqual(['Acme']);
    expect(page.rootEl.textContent).toContain('acme body');
  });

  test('switching tabs keeps unsaved changes and marks the tab they are on', () => {
    let instance!: AdvancedPage;
    class Page extends AdvancedPage {
      oninit(vnode: any) {
        super.oninit(vnode);
        instance = this;
      }
    }
    const page = mq(Page);

    expect(page).not.toHaveElement('.Tabs-indicator');

    instance.setting('search_min_length')('5');
    page.click('[data-tab="queue"]');

    expect(page).toHaveElement('[data-tab="queue"][aria-selected="true"]');
    expect(page).toHaveElement('[data-tab="search"] .Tabs-indicator');

    page.click('[data-tab="search"]');

    expect(instance.dirty()).toHaveProperty('search_min_length', '5');
  });

  test('a setting that was never saved is not marked as an unsaved change', () => {
    expect(app.data.settings.forum_short_name).toBeUndefined();

    const page = mq(BasicsPage);
    // The settings only exist once their fields have rendered.
    page.redraw();

    expect(page).not.toHaveElement('.Tabs-indicator');
  });

  test('admin search opens the tab a setting is on', async () => {
    const source = new GeneralSearchSource();
    const linkOf = async (query: string) => {
      await source.search(query, 10);
      return (source as any).results.get(query)[0]?.link;
    };

    expect(await linkOf('extension bisect')).toBe(app.route('advanced', { tab: 'maintenance' }));
    expect(await linkOf('header on phones')).toBe(app.route('appearance', { tab: 'theme-options' }));
    expect(await linkOf('custom footer')).toBe(app.route('appearance', { tab: 'custom-code' }));
    expect(await linkOf('acme unsectioned')).toBe(app.route('basics', { tab: 'home' }));
  });

  test('BasicsPage.content() still returns an array for extensions that push onto it', () => {
    const page = new BasicsPage();

    expect(Array.isArray(page.content())).toBe(true);
  });
});
