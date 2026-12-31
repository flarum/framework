import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import AppearancePage from '../../../../src/admin/components/AppearancePage';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';

beforeAll(() => bootstrapAdmin());

const themeSelectorToggle = (page: any): Element | null =>
  page.rootEl.querySelector('[data-setting="show_theme_selector"], .Form-group input[name="show_theme_selector"]') ??
  Array.from(page.rootEl.querySelectorAll('.Form-group')).find((g: any) => /Show color scheme selector/i.test(g.textContent)) ??
  null;

describe('AppearancePage', () => {
  beforeAll(() => {
    app.boot();
  });

  test('it renders', () => {
    const page = mq(AppearancePage);

    expect(page).toHaveElement('.AppearancePage');
  });

  describe('color schemes', () => {
    const configure = (settings: Record<string, string>) =>
      Object.assign(app.data.settings, { color_scheme: 'auto', allow_user_color_scheme: '1', disabled_color_schemes: '[]' }, settings);

    // What the page shows under each scheme's preview: its switch's state, or why it has none.
    const offers = (page: any): Record<string, boolean | string> =>
      Object.fromEntries(
        Array.from(page.rootEl.querySelectorAll('.AppearancePage-colorScheme')).map((card: any) => [
          card.querySelector('.ThemeMode').className.match(/ThemeMode--(\S+)/)[1],
          card.querySelector('input')?.checked ?? card.querySelector('.AppearancePage-colorScheme-note')?.textContent ?? 'nothing',
        ])
      );

    afterEach(() => configure({}));

    test.each(['auto', 'dark'])('offers the theme selector and the schemes when users can choose, with %s as the default', (scheme) => {
      configure({ color_scheme: scheme });
      const page = mq(AppearancePage, { tab: 'color-schemes' });

      expect(themeSelectorToggle(page)).toBeTruthy();
      expect(Object.keys(offers(page))).toHaveLength(5);
      expect(page).toContainRaw('Use the switches');
    });

    test('has a tab for colors and one for color schemes', () => {
      configure({});
      const colors = mq(AppearancePage, { tab: 'colors' }).rootEl.textContent;
      const schemes = mq(AppearancePage, { tab: 'color-schemes' }).rootEl.textContent;

      expect(colors).toContain('Colored Header');
      expect(colors).not.toContain('Allow users to choose');
      expect(schemes).not.toContain('Colored Header');

      const positions = ['Select a preview', 'Allow users to choose their own color scheme', 'Show color scheme selector in the header'].map(
        (label) => schemes.indexOf(label)
      );

      expect(positions).not.toContain(-1);
      expect(positions).toEqual([...positions].sort((a, b) => a - b));
    });

    test('each switch names its scheme to screen readers', () => {
      configure({ color_scheme: 'light' });
      const page = mq(AppearancePage, { tab: 'color-schemes' });

      const name = (id: string) => page.rootEl.querySelector(`.ThemeMode--${id} + .Checkbox input`).getAttribute('aria-label');

      expect(name('auto')).toBe('Offer System preference');
    });

    test('screen readers get the help with the schemes, when there is any', () => {
      configure({});
      expect(mq(AppearancePage, { tab: 'color-schemes' })).toHaveElement('[role="group"][aria-describedby="color-schemes-help"] #color-schemes-help');

      configure({ allow_user_color_scheme: '0' });
      expect(mq(AppearancePage, { tab: 'color-schemes' })).not.toHaveElement('[aria-describedby="color-schemes-help"]');
    });

    test('hides the theme selector and the schemes when users cannot choose', () => {
      configure({ allow_user_color_scheme: '0' });
      const page = mq(AppearancePage, { tab: 'color-schemes' });

      expect(themeSelectorToggle(page)).toBeFalsy();
      expect(Object.values(offers(page))).toEqual(Array(5).fill('nothing'));
      expect(page).not.toContainRaw('Use the switches');
    });

    test('choosing a default leaves whether users can choose alone', () => {
      configure({});
      let instance: any;
      class Page extends AppearancePage {
        oninit(vnode: any) {
          super.oninit(vnode);
          instance = this;
        }
      }
      const page = mq(Page, { tab: 'color-schemes' });

      page.click('.ThemeMode--light');

      expect(instance.dirty()).toHaveProperty('color_scheme', 'light');
      expect(instance.dirty()).not.toHaveProperty('allow_user_color_scheme');
    });

    test('turning a scheme off and on again leaves nothing to save', () => {
      configure({});
      let instance: any;
      class Page extends AppearancePage {
        oninit(vnode: any) {
          super.oninit(vnode);
          instance = this;
        }
      }
      mq(Page, { tab: 'color-schemes' });

      instance.setColorSchemeAvailable('dark-hc', false);
      expect(instance.dirty()).toHaveProperty('disabled_color_schemes', '["dark-hc"]');

      instance.setColorSchemeAvailable('dark-hc', true);
      expect(instance.dirty()).not.toHaveProperty('disabled_color_schemes');
    });

    test('the default has no switch, nor has what it needs', () => {
      configure({ color_scheme: 'light', disabled_color_schemes: '["light"]' });
      expect(offers(mq(AppearancePage, { tab: 'color-schemes' }))).toEqual({
        auto: true,
        light: 'Default',
        dark: true,
        'light-hc': true,
        'dark-hc': true,
      });

      configure({ color_scheme: 'auto', disabled_color_schemes: '["dark-hc"]' });
      expect(offers(mq(AppearancePage, { tab: 'color-schemes' }))).toEqual({
        auto: 'Default',
        light: 'Needed by the default',
        dark: 'Needed by the default',
        'light-hc': true,
        'dark-hc': false,
      });
    });

    test('following the system is not on offer without both light and dark', () => {
      configure({ color_scheme: 'light', disabled_color_schemes: '["dark"]' });

      expect(offers(mq(AppearancePage, { tab: 'color-schemes' }))).toMatchObject({ auto: 'Needs Light Mode and Dark Mode', dark: false });
    });

    test('using a switch does not change the default', () => {
      configure({ color_scheme: 'light' });
      let instance: any;
      class Page extends AppearancePage {
        oninit(vnode: any) {
          super.oninit(vnode);
          instance = this;
        }
      }
      const page = mq(Page, { tab: 'color-schemes' });
      const input = page.rootEl.querySelector('.ThemeMode--dark + .Checkbox input');
      input.checked = false;
      page.trigger('.ThemeMode--dark + .Checkbox input', 'change');

      expect(instance.dirty()).toHaveProperty('disabled_color_schemes', '["dark"]');
      expect(instance.dirty()).not.toHaveProperty('color_scheme');
    });
  });

  describe('phone header logo', () => {
    const label = 'Show the logo in the header on phones';
    const group = (page: any): any => Array.from(page.rootEl.querySelectorAll('.Form-group')).find((g: any) => g.textContent.includes(label));

    test('is first on the default Theme options tab', () => {
      const page = mq(AppearancePage);
      expect(page.rootEl.querySelector('input')).toBe(group(page).querySelector('input'));
      expect(page).not.toHaveElement('.AppearancePage-colors-input');
      expect(group(mq(AppearancePage, { tab: 'colors' }))).toBeUndefined();
      expect(group(mq(AppearancePage, { tab: 'logos' }))).toBeUndefined();
    });

    // A saved choice would keep a new default from reaching the forum.
    test('is saved only once the admin changes it', () => {
      // The default, as the server merges it into the settings.
      Object.assign(app.data.settings, { phone_header_logo: false });
      let instance: any;
      class Page extends AppearancePage {
        oninit(vnode: any) {
          super.oninit(vnode);
          instance = this;
        }
      }
      mq(Page);

      instance.setting('email_logo_height')('77');
      expect(instance.dirty()).toHaveProperty('email_logo_height', '77');
      expect(instance.dirty()).not.toHaveProperty('phone_header_logo');

      instance.setting('phone_header_logo')(true);
      expect(instance.dirty()).toHaveProperty('phone_header_logo', true);

      delete (app.data.settings as any).phone_header_logo;
    });
  });

  describe.each([
    ['phone header logo', 'theme-options', 'Show the logo in the header on phones', 'themePhoneHeaderLogo', 'show'],
    ['opening as an app', 'logos', 'Open as an app from the home screen', 'themeOpenAsApp', 'open'],
  ])('%s, which an extension can decide', (_name, tab, label, payload, key) => {
    const group = (): any =>
      Array.from(mq(AppearancePage, { tab }).rootEl.querySelectorAll('.Form-group')).find((g: any) => g.textContent.includes(label));

    afterEach(() => delete (app.data as any)[payload]);

    test('is for the admin to choose', () => {
      expect(group().querySelector('input').disabled).toBe(false);
    });

    test.each([true, false])('is locked when an extension sets it to %s', (state) => {
      const help = group().querySelector('.helpText').textContent;
      (app.data as any)[payload] = { [key]: state, owner: 'Acme Theme' };
      const locked = group();
      const input = locked.querySelector('input');

      expect(input.disabled).toBe(true);
      expect(input.checked).toBe(state);
      expect(locked.textContent).toContain(help);
      expect(locked.textContent).toContain('Set by Acme Theme');
    });
  });

  test.each(['theme-options', 'colors', 'color-schemes', 'logos', 'custom-code'])('has one save button on the %s tab', (tab) => {
    const page = mq(AppearancePage, { tab });

    expect(page).toHaveElement(`[data-tab="${tab}"][aria-selected="true"]`);
    expect(page.rootEl.querySelectorAll('button[type="submit"]')).toHaveLength(1);
  });
});
