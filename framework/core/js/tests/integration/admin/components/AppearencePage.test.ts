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
      const page = mq(AppearancePage);

      expect(themeSelectorToggle(page)).toBeTruthy();
      expect(Object.keys(offers(page))).toHaveLength(5);
      expect(page).toContainRaw('Use the switches');
    });

    test('has a section for colors and one for color schemes', () => {
      configure({});
      const page = mq(AppearancePage);
      const text = (id: string) => page.rootEl.querySelector(id).textContent;

      expect(text('#appearance-colors')).toContain('Colored Header');
      expect(text('#appearance-colors')).not.toContain('Allow users to choose');

      const positions = ['Select a preview', 'Allow users to choose their own color scheme', 'Show color scheme selector in the header'].map((label) =>
        text('#appearance-color-schemes').indexOf(label)
      );

      expect(positions).not.toContain(-1);
      expect(positions).toEqual([...positions].sort((a, b) => a - b));
      expect(page.rootEl.querySelectorAll('#appearance-colors button[type="submit"]')).toHaveLength(0);
      expect(page.rootEl.querySelectorAll('#appearance-color-schemes button[type="submit"]')).toHaveLength(1);
    });

    test('each switch names its scheme to screen readers', () => {
      configure({ color_scheme: 'light' });
      const page = mq(AppearancePage);

      const name = (id: string) => page.rootEl.querySelector(`.ThemeMode--${id} + .Checkbox input`).getAttribute('aria-label');

      expect(name('auto')).toBe('Offer System preference');
    });

    test('screen readers get the help with the schemes, when there is any', () => {
      configure({});
      expect(mq(AppearancePage)).toHaveElement('[role="group"][aria-describedby="color-schemes-help"] #color-schemes-help');

      configure({ allow_user_color_scheme: '0' });
      expect(mq(AppearancePage)).not.toHaveElement('[aria-describedby="color-schemes-help"]');
    });

    test('hides the theme selector and the schemes when users cannot choose', () => {
      configure({ allow_user_color_scheme: '0' });
      const page = mq(AppearancePage);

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
      const page = mq(Page);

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
      mq(Page);

      instance.setColorSchemeAvailable('dark-hc', false);
      expect(instance.dirty()).toHaveProperty('disabled_color_schemes', '["dark-hc"]');

      instance.setColorSchemeAvailable('dark-hc', true);
      expect(instance.dirty()).not.toHaveProperty('disabled_color_schemes');
    });

    test('the default has no switch, nor has what it needs', () => {
      configure({ color_scheme: 'light', disabled_color_schemes: '["light"]' });
      expect(offers(mq(AppearancePage))).toEqual({ auto: true, light: 'Default', dark: true, 'light-hc': true, 'dark-hc': true });

      configure({ color_scheme: 'auto', disabled_color_schemes: '["dark-hc"]' });
      expect(offers(mq(AppearancePage))).toEqual({
        auto: 'Default',
        light: 'Needed by the default',
        dark: 'Needed by the default',
        'light-hc': true,
        'dark-hc': false,
      });
    });

    test('following the system is not on offer without both light and dark', () => {
      configure({ color_scheme: 'light', disabled_color_schemes: '["dark"]' });

      expect(offers(mq(AppearancePage))).toMatchObject({ auto: 'Needs Light Mode and Dark Mode', dark: false });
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
      const page = mq(Page);
      const input = page.rootEl.querySelector('.ThemeMode--dark + .Checkbox input');
      input.checked = false;
      page.trigger('.ThemeMode--dark + .Checkbox input', 'change');

      expect(instance.dirty()).toHaveProperty('disabled_color_schemes', '["dark"]');
      expect(instance.dirty()).not.toHaveProperty('color_scheme');
    });
  });

  test.each([
    ['no theme sets the app icon', {}],
    ['a theme sets the app icon', { app_icon: 'Theme' }],
  ])('shows one save button in the Logos & icons section when %s', (_, themeImages) => {
    const previous = app.data.themeImages;
    app.data.themeImages = themeImages;

    const page = mq(AppearancePage);

    expect(page.rootEl.querySelectorAll('#appearance-logos button[type="submit"]')).toHaveLength(1);

    app.data.themeImages = previous;
  });

  test('keeps the Logos & icons save button when an extension removes the splash screen item', () => {
    class WithoutSplashScreen extends AppearancePage {
      brandingItems() {
        const items = super.brandingItems();
        items.remove('splash-screen');
        return items;
      }
    }

    const page = mq(WithoutSplashScreen);

    expect(page.rootEl.querySelectorAll('#appearance-logos button[type="submit"]')).toHaveLength(1);
  });
});
