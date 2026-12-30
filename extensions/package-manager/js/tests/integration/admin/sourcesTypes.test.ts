import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import mq from 'mithril-query';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import type { ConfirmOptions } from 'flarum/common/components/ConfirmModal';
import SourcesTab from '../../../src/admin/components/SourcesTab';

// Fixtures hold types and kinds the Sources form cannot add but composer.json and auth.json can (flarum/framework#5585).

let answer: any = null;
let sent: any[] = [];
let asked: { options: ConfirmOptions; answer: (confirmed: boolean) => void }[] = [];

const flush = () => new Promise((r) => setTimeout(r, 0));

beforeAll(() => {
  bootstrapAdmin();
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));

  (app as any).request = (options: any) => {
    if (options.method === 'POST') sent.push(options.body);

    return Promise.resolve(answer);
  };
  app.confirm = (options: ConfirmOptions) => {
    let resolve: (confirmed: boolean) => void = () => {};
    const answered = new Promise<boolean>((r) => (resolve = r));
    asked.push({ options, answer: resolve });

    return answered;
  };
});

beforeEach(() => {
  sent = [];
  asked = [];
});

async function render(repositories: { type: string; url: string }[], stored: { kind: string; host: string; username: string | null }[] = []) {
  answer = {
    repositories,
    types: ['vcs', 'composer', 'path'],
    stability: { minimumStability: 'stable', preferStable: true },
    auth: { stored },
    note: '',
  };

  const tab = mq(SourcesTab);
  await flush();
  tab.redraw();

  return tab;
}

describe('SourcesTab repository types', () => {
  test('an artifact repository is named, and by its path', async () => {
    const tab = await render([{ type: 'artifact', url: '/srv/zips/' }]);
    tab.should.not.contain('repositories.types.');
    tab.should.contain('Folder of package archives');
    tab.should.have('.ExtensionManager-src-tileName');
    expect(tab.find('.ExtensionManager-src-tileName')[0].textContent).toBe('/srv/zips/');
    tab.should.have('.fa-file-zipper');
  });

  test('a type without a label shows its own name, with a neutral icon', async () => {
    const tab = await render([{ type: 'acme-plugin', url: 'https://repo.example.com/feed' }]);
    tab.should.not.contain('repositories.types.');
    expect(tab.find('.ExtensionManager-src-groupHead')[0].textContent).toContain('acme-plugin');
    expect(tab.find('.ExtensionManager-src-tileName')[0].textContent).toBe('https://repo.example.com/feed');
    tab.should.have('.fa-box');
  });

  test("a named version-control driver is shown like vcs", async () => {
    const tab = await render([{ type: 'github', url: 'https://github.com/acme/private-ext' }]);
    tab.should.not.contain('repositories.types.');
    tab.should.not.have('.ExtensionManager-src-tile .ExtensionManager-tag');
    expect(tab.find('.ExtensionManager-src-tileName')[0].textContent).toBe('private-ext');
    tab.should.contain('github.com');
  });

  test('a credential kind without a label shows its own name', async () => {
    const tab = await render(
      [],
      [
        { kind: 'gitlab-oauth', host: 'gitlab.example.com', username: null },
        { kind: 'github-oauth', host: 'github.com', username: null },
      ]
    );
    const badges = tab.find('.ExtensionManager-src-item .ExtensionManager-tag').map((b: Element) => b.textContent);

    tab.should.not.contain('auth_config.types.');
    expect(badges).toContain('gitlab-oauth');
    expect(badges).toContain('GitHub token');
  });
});

describe('SourcesTab removals', () => {
  const url = 'https://github.com/acme/private-ext';

  test('a repository is removed only once confirmed', async () => {
    const tab = await render([{ type: 'vcs', url }]);

    tab.click('.ExtensionManager-src-tile .ExtensionManager-remove');
    expect(asked).toHaveLength(1);
    expect(asked[0].options.danger).toBe(true);
    expect(sent).toEqual([]);

    asked[0].answer(false);
    await flush();
    expect(sent).toEqual([]);

    tab.click('.ExtensionManager-src-tile .ExtensionManager-remove');
    asked[1].answer(true);
    await flush();
    expect(sent).toEqual([{ action: 'remove-repository', url }]);
  });

  test('a credential is removed only once confirmed', async () => {
    const tab = await render([], [{ kind: 'http-basic', host: 'repo.example.com', username: 'forum' }]);

    tab.click('.ExtensionManager-src-item .ExtensionManager-remove');
    expect(sent).toEqual([]);

    asked[0].answer(true);
    await flush();
    expect(sent).toEqual([{ action: 'remove-auth', kind: 'http-basic', host: 'repo.example.com' }]);
  });
});

describe('SourcesTab credentials', () => {
  test('saves what was typed, then clears the secret', async () => {
    const tab = await render([]);

    tab.setValue('.ExtensionManager-secret input', 'ghp_secret');
    tab.trigger('.ExtensionManager-src-add--auth', 'submit');
    await flush();
    tab.redraw();

    expect(sent).toEqual([{ action: 'set-auth', kind: 'github-oauth', host: 'github.com', username: '', secret: 'ghp_secret' }]);
    expect(tab.find('.ExtensionManager-secret input')[0].value).toBe('');
  });

  test('the secret is hidden until asked for', async () => {
    const tab = await render([]);

    expect(tab.find('.ExtensionManager-secret input')[0].type).toBe('password');
    tab.click('.ExtensionManager-secret .Button');
    expect(tab.find('.ExtensionManager-secret input')[0].type).toBe('text');
  });
});
