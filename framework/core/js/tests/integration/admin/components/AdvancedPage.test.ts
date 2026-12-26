import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import AdvancedPage from '../../../../src/admin/components/AdvancedPage';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';

beforeAll(() => bootstrapAdmin());

describe('AdvancedPage', () => {
  beforeAll(() => {
    app.boot();
  });

  test('it renders', () => {
    const page = mq(AdvancedPage);

    expect(page).toHaveElement('.AdvancedPage');
  });

  test('token lifetime units use the Select component', () => {
    app.data.accessTokenLifetimes = [
      { type: 'session', lifetime: 3600 },
      { type: 'session_remember', lifetime: 157680000 },
    ];

    const page = mq(AdvancedPage, { tab: 'sessions' });

    expect(page).toHaveElement('.SessionLifetime-unit.Select');
    expect(page.find('.SessionLifetime-unit .Select-caret')).toHaveLength(2);
    expect(page).toHaveElement('.SessionLifetime-unit option[value="days"]');
  });

  test('changing a token lifetime unit keeps the number', () => {
    app.data.accessTokenLifetimes = [{ type: 'session', lifetime: 3 * 3600 }];

    const page = mq(AdvancedPage, { tab: 'sessions' });
    const select = page.first('.SessionLifetime-unit select') as HTMLSelectElement;

    select.removeAttribute('value');
    select.value = 'days';
    const change = select.ownerDocument.createEvent('Event');
    change.initEvent('change', true, true);
    select.dispatchEvent(change);
    page.redraw();

    expect((page.first('.SessionLifetime-value') as HTMLInputElement).value).toBe('3');
    expect((page.first('.SessionLifetime-unit select') as HTMLSelectElement).value).toBe('days');
  });

  describe('external assets tab', () => {
    beforeEach(() => {
      app.data.settings.external_assets_overrides = '{}';
      app.data.externalAssetsAdmin = { assets: [], byConfig: false };
    });

    test('shows an empty message when no external assets are registered', () => {
      const page = mq(AdvancedPage, { tab: 'external_assets' });

      expect(page).toHaveElement('.InfoTile');
      expect(page).not.toHaveElement('.ExternalAssets-card[data-asset-id]');
    });

    test('customizes a registered asset, adds a fallback with SRI, and resets to default', () => {
      app.data.externalAssetsAdmin = {
        byConfig: false,
        assets: [
          {
            id: 'katex',
            type: 'script',
            label: 'KaTeX',
            extension: 'acme-math',
            frontends: ['forum'],
            defaultSources: [{ url: 'https://cdn.jsdelivr.net/npm/katex/katex.min.js' }],
          },
        ],
      };

      let pageInstance!: AdvancedPage;
      const page = mq(AdvancedPage, { tab: 'external_assets', oninit: (vnode: any) => (pageInstance = vnode.state) });

      expect(page).toHaveElement('.ExternalAssets-group[data-extension="acme-math"]');
      expect(page).toHaveElement('.ExternalAssets-card[data-asset-id="katex"]');
      expect(page).toHaveElement('.ExternalAssets-defaultPreview');
      expect(page).toContainRaw('KaTeX');

      page.click('.ExternalAssets-customize');

      const urlInput = page.first('.ExternalAssets-url') as HTMLInputElement;
      const sriInput = page.first('.ExternalAssets-sri') as HTMLInputElement;
      urlInput.value = 'https://mirror.example.cn/katex.min.js';
      urlInput.dispatchEvent(new urlInput.ownerDocument.defaultView!.Event('input', { bubbles: true }));
      sriInput.value = 'sha384-abc';
      sriInput.dispatchEvent(new sriInput.ownerDocument.defaultView!.Event('input', { bubbles: true }));
      page.redraw();

      page.click('.ExternalAssets-addFallback');
      const urlInputs = page.find('.ExternalAssets-url') as HTMLInputElement[];
      expect(urlInputs).toHaveLength(2);
      urlInputs[1].value = 'https://unpkg.com/katex/katex.min.js';
      urlInputs[1].dispatchEvent(new urlInputs[1].ownerDocument.defaultView!.Event('input', { bubbles: true }));
      page.redraw();

      expect(JSON.parse(pageInstance.setting('external_assets_overrides')())).toEqual({
        katex: [{ url: 'https://mirror.example.cn/katex.min.js', integrity: 'sha384-abc' }, { url: 'https://unpkg.com/katex/katex.min.js' }],
      });

      page.click('.ExternalAssets-reset');
      expect(JSON.parse(pageInstance.setting('external_assets_overrides')())).toEqual({});
    });

    test('shows a read-only summary when configured in config.php', () => {
      app.data.externalAssetsAdmin = {
        byConfig: true,
        assets: [],
        config: {
          timeout: 5000,
          overrides: { katex: [{ url: 'https://custom.example.com/katex.js' }] },
        },
      };

      const page = mq(AdvancedPage, { tab: 'external_assets' });

      expect(page).toHaveElement('.ExternalAssets-summary');
      expect(page).toContainRaw('https://custom.example.com/katex.js');
      expect(page).not.toHaveElement('.ExternalAssets-customize');
      expect(page).not.toHaveElement('.ExternalAssets-card');
    });
  });
});
