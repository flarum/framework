import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import mq from 'mithril-query';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import DiscoverTab from '../../../src/admin/components/DiscoverTab';
import FoundIcon from '../../../src/admin/components/FoundIcon';
import type { DiscoverPayload, Found, FoundIcon as IconData } from '../../../src/admin/types';

const upload: Found = {
  name: 'fof/upload',
  title: 'FoF Upload',
  description: 'Uploads.',
  downloads: 261061,
  abandoned: false,
  installed: false,
  url: 'https://flarum.org/extensions/fof/upload',
  supportUrl: 'https://discuss.flarum.org/d/4154',
  releasedAt: '2026-12-21T07:33:32Z',
  author: { name: 'Friends of Flarum', url: 'https://flarum.org/extensions/fof', verified: true },
  icon: { name: 'fas fa-file-arrow-up', image: null, color: '#ffffff', backgroundColor: '#e74c3c' },
};
const fromPackagist: Found = { name: 'acme/widget', description: 'A widget.', downloads: 5, abandoned: false, installed: false };

let asked: string[] = [];
let answers: DiscoverPayload[] = [];

beforeAll(() => {
  bootstrapAdmin();
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));

  (app as any).request = ({ url }: { url: string }) => {
    if (url.includes('/discover/compat')) return new Promise(() => {});
    asked.push(url);
    const answer = answers.shift();
    return answer ? Promise.resolve(answer) : Promise.reject(new Error('down'));
  };
});

beforeEach(() => {
  asked = [];
});

const settle = () => new Promise((resolve) => setTimeout(resolve));

async function tab(...payloads: DiscoverPayload[]) {
  answers = payloads;
  const out = mq(DiscoverTab, { starting: false, oninstall: () => {} });
  await settle();
  out.redraw();

  return out;
}

describe('a card in Find extensions', () => {
  test('shows what flarum.org knows', async () => {
    const out = await tab({ results: [upload], source: 'flarum.org' });
    const hrefs = out.find('.ExtensionManager-card a').map((a: HTMLAnchorElement) => a.getAttribute('href'));

    expect(out.first('.ExtensionManager-name').textContent).toBe('FoF Upload');
    expect(out.first('.ExtensionManager-pkg').textContent).toBe('fof/upload');
    expect(out.first('.ExtensionManager-meta').textContent).toContain('by Friends of Flarum');
    expect(out.first('.ExtensionManager-meta').textContent).toContain('Updated');
    expect(hrefs).toEqual([upload.url, upload.author!.url, upload.supportUrl]);
  });

  test('marks an experienced developer, outside the link with their name', async () => {
    const other = { ...upload, name: 'acme/foo', author: { name: 'Acme', url: 'https://flarum.org/extensions/acme', verified: false } };
    const out = await tab({ results: [upload, other], source: 'flarum.org' });

    expect(out.find('.ExtensionManager-experienced')).toHaveLength(1);
    expect(out.first('.ExtensionManager-experienced').getAttribute('aria-label')).toBe('Experienced developer');
    expect(out.first('.ExtensionManager-experienced').closest('a')).toBeNull();
    expect(out.first('.ExtensionManager-card').contains(out.first('.ExtensionManager-experienced'))).toBe(true);
  });

  test('keeps the mark next to the name where a language puts "by" after it', async () => {
    const key = 'flarum-extension-manager.admin.sections.discover.extension.by';
    const english = app.translator.translations[key] as string;

    app.translator.addTranslations({ [key]: '{author} tarafından' });
    const out = await tab({ results: [upload], source: 'flarum.org' });
    app.translator.addTranslations({ [key]: english });

    expect(out.first('.ExtensionManager-experienced').nextSibling!.textContent).toContain('tarafından');
  });

  test('does without it for a result from Packagist', async () => {
    const out = await tab({ results: [fromPackagist], source: 'packagist' });

    expect(out.first('.ExtensionManager-name').textContent).toBe('widget');
    expect(out.first('.ExtensionManager-icon').textContent).toBe('W');
    expect(out.find('.ExtensionManager-card a').map((a: HTMLAnchorElement) => a.getAttribute('href'))).toEqual([
      'https://packagist.org/packages/acme/widget',
    ]);
    expect(out.first('.ExtensionManager-meta').textContent!.trim()).toBe('5 downloads');
  });
});

describe('Show more', () => {
  test('asks the source of the first page, and can be pressed again after it failed', async () => {
    const out = await tab(
      { results: [upload], source: 'flarum.org', more: true, page: 1 },
      { results: [], source: 'flarum.org', more: true, page: 2, error: 'Not now.' },
      { results: [fromPackagist], source: 'flarum.org', more: false, page: 2 }
    );

    out.click('.ExtensionManager-more .Button');
    await settle();
    out.redraw();

    expect(asked[1]).toContain('page=2');
    expect(asked[1]).toContain('source=flarum.org');
    expect(out.first('.ExtensionManager-more').textContent).toContain('Not now.');
    expect(out.find('.ExtensionManager-card')).toHaveLength(1);

    out.click('.ExtensionManager-more .Button');
    await settle();
    out.redraw();

    expect(asked[2]).toBe(asked[1]);
    expect(out.find('.ExtensionManager-card')).toHaveLength(2);
    out.should.not.have('.ExtensionManager-more');
  });
});

test('after a search that failed, Show more continues the results on screen', async () => {
  const out = await tab({ results: [fromPackagist], source: 'packagist', more: true, page: 3 });

  out.setValue('input[type="search"]', 'other');
  out.trigger('form', 'submit');
  await settle();
  out.redraw();
  out.click('.ExtensionManager-more .Button');
  await settle();
  out.redraw();

  expect(asked[1]).toContain('q=other');
  expect(asked[2]).toContain('page=4&q=&category=&source=packagist');
  out.should.have('.ExtensionManager-more .Button');
});

describe('the icon', () => {
  const image: IconData = { name: null, image: 'https://flarum.org/storage/extension-icons/a.svg?v=1', color: null, backgroundColor: '#000000' };

  test('an image is loaded lazily and without a referrer', () => {
    const img = mq(FoundIcon, { icon: image, title: 'Markdown' }).first('img');

    expect(img.getAttribute('src')).toBe(image.image);
    expect(img.getAttribute('loading')).toBe('lazy');
    expect(img.getAttribute('referrerpolicy')).toBe('no-referrer');
    expect(img.getAttribute('alt')).toBe('');
  });

  test('an image that cannot be loaded gives way to the initial, in the forum’s colours', () => {
    const out = mq(FoundIcon, { icon: image, title: 'Markdown' });

    out.trigger('img', 'error');

    out.should.not.have('img');
    expect(out.first('.ExtensionManager-icon').textContent).toBe('M');
    expect((out.first('.ExtensionManager-icon') as HTMLElement).style.backgroundColor).toBe('');
  });

  test('a Font Awesome icon is drawn in its colours', () => {
    const out = mq(FoundIcon, { icon: upload.icon, title: 'FoF Upload' });

    out.should.have('.icon.fa-file-arrow-up');
    expect((out.first('.ExtensionManager-icon') as HTMLElement).style.backgroundColor).not.toBe('');
  });
});
