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

    // In the order the schemes are registered.
    const ids = (page: any): Record<string, HTMLInputElement> => {
      const inputs = page.rootEl.querySelectorAll('.AppearancePage-availableColorScheme input');

      return Object.fromEntries(['auto', 'light', 'dark', 'light-hc', 'dark-hc'].map((id, index) => [id, inputs[index]]));
    };

    afterEach(() => configure({}));

    test.each(['auto', 'dark'])('offers the theme selector and the schemes when users can choose, with %s as the default', (scheme) => {
      configure({ color_scheme: scheme });
      const page = mq(AppearancePage);

      expect(themeSelectorToggle(page)).toBeTruthy();
      expect(page.rootEl.querySelectorAll('.AppearancePage-availableColorScheme')).toHaveLength(5);
    });

    test('keeps the settings about color schemes together, after the ones about colors', () => {
      configure({});
      const text = mq(AppearancePage).rootEl.querySelector('#appearance-colors').textContent;
      const positions = [
        'Colored Header',
        'Default Color Scheme',
        'Allow users to choose their own color scheme',
        'Show color scheme selector in the header',
        'Color schemes users can choose',
      ].map((label) => text.indexOf(label));

      expect(positions).not.toContain(-1);
      expect(positions).toEqual([...positions].sort((a, b) => a - b));
    });

    test('hides the theme selector and the schemes when users cannot choose', () => {
      configure({ allow_user_color_scheme: '0' });
      const page = mq(AppearancePage);

      expect(themeSelectorToggle(page)).toBeFalsy();
      expect(page.rootEl.querySelectorAll('.AppearancePage-availableColorScheme')).toHaveLength(0);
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

    test('the default cannot be turned off, nor what it needs', () => {
      configure({ color_scheme: 'light', disabled_color_schemes: '["light"]' });
      let schemes = ids(mq(AppearancePage));

      expect([schemes.light.checked, schemes.light.disabled]).toEqual([true, true]);
      expect(schemes.dark.disabled).toBe(false);

      configure({ color_scheme: 'auto' });
      schemes = ids(mq(AppearancePage));

      expect([schemes.auto.disabled, schemes.light.disabled, schemes.dark.disabled]).toEqual([true, true, true]);
      expect(schemes['dark-hc'].disabled).toBe(false);
    });

    test('a scheme that cannot be changed says why', () => {
      configure({ color_scheme: 'light', disabled_color_schemes: '["dark"]' });
      const page = mq(AppearancePage);
      const reasons = Array.from(page.rootEl.querySelectorAll('.AppearancePage-availableColorScheme')).map(
        (row: any) => !!row.querySelector('.AppearancePage-availableColorScheme-reason')
      );

      expect(reasons).toEqual([true, true, false, false, false]);
    });

    test('following the system is not on offer without both light and dark', () => {
      configure({ color_scheme: 'light', disabled_color_schemes: '["dark"]' });
      const { auto, dark } = ids(mq(AppearancePage));

      expect(dark.checked).toBe(false);
      expect([auto.checked, auto.disabled]).toEqual([false, true]);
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
