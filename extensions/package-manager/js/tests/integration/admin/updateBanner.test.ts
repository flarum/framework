import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import mq from 'mithril-query';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import type { FlarumRequestOptions } from 'flarum/common/Application';
import UpdateBanner from '../../../src/admin/components/UpdateBanner';
import type { PendingUpdatesPayload } from '../../../src/admin/types';

let requests: FlarumRequestOptions<PendingUpdatesPayload>[] = [];
let answer: PendingUpdatesPayload;
let failure: Error | null = null;

const flush = () => new Promise((r) => setTimeout(r, 0));

const update = (name: string) => ({ package: 'acme/' + name.toLowerCase(), name, from: '1.0.0', to: '1.1.0' });

beforeAll(() => {
  bootstrapAdmin();
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));
});

beforeEach(() => {
  localStorage.clear();
  requests = [];
  failure = null;
  answer = { available: [update('Polls'), update('Links')], checkedAt: Math.floor(Date.now() / 1000) - 7200, uncheckable: 1 };

  app.request = ((options: FlarumRequestOptions<PendingUpdatesPayload>) => {
    requests.push(options);

    return failure ? Promise.reject(failure) : Promise.resolve(answer);
  }) as typeof app.request;
});

async function render() {
  const banner = mq(UpdateBanner);
  await flush();
  banner.redraw();

  return banner;
}

describe('the dashboard’s update alert', () => {
  test('asks only for the updates, not for the whole state', async () => {
    await render();

    expect(requests.map((r) => r.url)).toEqual([app.forum.attribute('apiUrl') + '/extension-manager/updates']);
  });

  test('names what is out of date, and how old the check is', async () => {
    const banner = await render();

    banner.should.have('.AlertWidget .Alert');
    banner.should.contain('2 packages have a newer version');
    banner.should.contain('Polls');
    banner.should.contain('1.0.0 → 1.1.0');
    banner.should.contain('2 hours ago');
    banner.should.contain('1 package could not be checked');
  });

  test('names four at most, and counts the rest', async () => {
    answer.available = ['A', 'B', 'C', 'D', 'E', 'F'].map(update);
    const banner = await render();

    banner.should.contain('and 2 more');
    expect(banner.find('.ExtensionManager-updates-list strong').map((name: Element) => name.textContent)).toEqual(['A', 'B', 'C', 'D']);
  });

  test('dismissing it asks the server nothing, and lasts until another package is out of date', async () => {
    const banner = await render();

    banner.click('.Alert-dismiss');
    banner.should.not.have('.Alert');
    expect(requests).toHaveLength(1);

    (await render()).should.not.have('.Alert');

    answer.available.push(update('Upload'));
    (await render()).should.have('.Alert');
  });

  test('draws nothing when everything is up to date, or the check cannot be read', async () => {
    answer.available = [];
    (await render()).should.not.have('.Widget');

    answer.available = [update('Polls')];
    failure = new Error('500');
    (await render()).should.not.have('.Widget');
  });
});
