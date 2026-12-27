import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import ExtensionManagerPage from '../../../src/admin/components/ExtensionManagerPage';
import type { Installed } from '../../../src/admin/types';

beforeAll(() => {
  bootstrapAdmin();
  app.boot();
});

function icon(installed: Partial<Installed>): HTMLElement {
  const page = Object.create(ExtensionManagerPage.prototype);
  // Into jsdom rather than mithril-query, whose own DOM drops data: images.
  const root = document.createElement('div');
  m.render(root, page.cardTop({ id: 'acme-foo', name: 'Foo', package: 'acme/foo', icon: null, ...installed }));

  return root.querySelector<HTMLElement>('.ExtensionManager-icon')!;
}

describe('the icon on an installed extension’s card', () => {
  test('an image is shown as core shows it, with no letter over it', () => {
    const el = icon({ icon: { backgroundColor: '#123456', backgroundImage: "url('data:image/svg+xml;base64,AAAA')", backgroundSize: '80%' } });

    expect(el.style.backgroundImage).toContain('data:image/svg+xml;base64,AAAA');
    expect(el.style.backgroundSize).toBe('80%');
    expect(el.textContent).toBe('');
  });

  test('a Font Awesome icon is drawn in its colours', () => {
    const el = icon({ icon: { name: 'fas fa-tags', backgroundColor: '#123456', color: '#ffffff' } });

    expect(el.querySelector('.fa-tags')).not.toBeNull();
    expect(el.style.backgroundColor).not.toBe('');
    expect(el.textContent).toBe('');
  });

  test('without an icon, its initial', () => {
    expect(icon({}).textContent).toBe('F');
    expect(icon({ icon: { backgroundColor: '#123456' } }).textContent).toBe('F');
  });

  test('a library gets a box', () => {
    const el = icon({ library: true });

    expect(el.querySelector('.fa-box')).not.toBeNull();
    expect(el.textContent).toBe('');
  });
});
