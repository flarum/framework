import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import mq from 'mithril-query';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import TrashPanel from '../../../src/admin/components/TrashPanel';
import type { TrashPayload } from '../../../src/admin/types';

const payload = (attrs: Partial<TrashPayload> = {}): TrashPayload => ({
  settings: { keepDays: 1, keepRuns: 2 },
  trashBytes: 94 * 1024 * 1024,
  trashFiles: 15340,
  trashCount: 79,
  keptCount: 79,
  removeCount: 0,
  removeBytes: 0,
  removeFiles: 0,
  lastPrune: null,
  pruned: null,
  ...attrs,
});

async function render(answer: TrashPayload) {
  app.request = (() => Promise.resolve(answer)) as typeof app.request;

  const panel = mq(TrashPanel);
  await new Promise((r) => setTimeout(r, 0));
  panel.redraw();

  return panel;
}

beforeAll(() => {
  bootstrapAdmin();
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));
});

describe('the rollback copies panel', () => {
  test('says how many files the copies take up', async () => {
    const panel = await render(payload());

    panel.should.contain('94 MB in 79 copies (15,340 files and folders)');
  });

  test('says the rules are what keeps the copies when nothing can be tidied', async () => {
    const panel = await render(payload());

    panel.should.contain('Nothing. Every copy is kept by the rules below.');
    panel.should.have('button[disabled] .fa-broom');
  });

  test('matches its wording to the numbers', async () => {
    const one = await render(payload());
    one.should.contain('Copies from the last day or the last 2 updates are kept');
    expect(one.find('.ExtensionManager-trashField span:last-child').map((el) => el.textContent)).toEqual(['day', 'updates']);

    const other = await render(payload({ settings: { keepDays: 30, keepRuns: 1 } }));
    other.should.contain('Copies from the last 30 days or the last update are kept');
    expect(other.find('.ExtensionManager-trashField span:last-child').map((el) => el.textContent)).toEqual(['days', 'update']);
  });

  test('says how many files tidying would remove', async () => {
    const panel = await render(payload({ removeCount: 53, removeBytes: 60 * 1024 * 1024, removeFiles: 10226 }));

    panel.should.contain('60 MB in 53 items (10,226 files and folders)');
    panel.should.not.have('button[disabled] .fa-broom');
  });
});
