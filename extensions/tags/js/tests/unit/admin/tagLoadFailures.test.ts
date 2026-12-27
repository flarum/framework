import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import PermissionGrid from 'flarum/admin/components/PermissionGrid';
import Stream from 'flarum/common/utils/Stream';
import { jest } from '@jest/globals';
import mq from 'mithril-query';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import addTagsPermissionScope from '../../../src/admin/addTagsPermissionScope';
import SelectTagsSettingComponent from '../../../src/admin/components/SelectTagsSettingComponent';
import TagsPage from '../../../src/admin/components/TagsPage';
import Tag from '../../../src/common/models/Tag';

const coreJsDir = resolve(dirname(fileURLToPath(import.meta.url)), '../../../../../../framework/core/js');

let load: jest.Mock<() => Promise<unknown>>;

beforeAll(() => {
  const cwd = process.cwd();

  try {
    process.chdir(coreJsDir);
    bootstrapAdmin();
  } finally {
    process.chdir(cwd);
  }

  app.boot();
  (app.store.models as any).tags = Tag;
  addTagsPermissionScope();
});

beforeEach(() => {
  load = jest.fn<() => Promise<unknown>>().mockRejectedValue(new Error('unavailable'));
  app.tagList = { load } as any;
});

afterEach(() => jest.restoreAllMocks());

// Jest fails the test if a rejection goes unhandled, which Node reports late.
const settle = () => new Promise((resolve) => setTimeout(resolve, 10));

describe('when the tags fail to load', () => {
  it('the permission grid says so, rather than appear without its tag columns', async () => {
    const grid = mq(PermissionGrid as any, {});
    expect(grid).toHaveElement('.LoadingIndicator');

    await settle();
    grid.redraw();

    expect(grid).not.toHaveElement('.LoadingIndicator');
    expect(grid).not.toHaveElement('.PermissionGrid');
    expect(grid).toHaveElement('.Placeholder');
  });

  it("the extension's page says so in place of the tag tree", async () => {
    jest.spyOn(ExtensionPage.prototype, 'oninit').mockImplementation(() => {});
    const page = new (TagsPage as any)();
    page.oninit({});
    const content = () => mq({ view: () => page.content() });
    expect(content()).toHaveElement('.LoadingIndicator');

    await settle();

    expect(content()).not.toHaveElement('.LoadingIndicator');
    expect(content()).not.toHaveElement('.TagsContent');
    expect(content()).toHaveElement('.Placeholder');
  });

  it('the tags setting says so, and does not repeat the request on every redraw', async () => {
    const setting = mq(SelectTagsSettingComponent as any, { settingValue: Stream('["1"]'), label: 'Tags' });
    expect(setting).toHaveElement('.LoadingIndicator');

    await settle();
    setting.redraw();
    await settle();
    setting.redraw();

    expect(load).toHaveBeenCalledTimes(1);
    expect(setting).not.toHaveElement('.LoadingIndicator');
    expect(setting).not.toHaveElement('button');
    expect(setting).toHaveElement('.SelectTagsSettingComponent-error');
  });
});

it('the tags setting shows the chosen tags once they load', async () => {
  const tags = app.store.pushPayload<Tag[]>({
    data: [
      { type: 'tags', id: '1', attributes: { name: 'General', slug: 'general' } },
      { type: 'tags', id: '2', attributes: { name: 'Other', slug: 'other' } },
    ],
  } as any);
  load.mockResolvedValue(tags);

  const setting = mq(SelectTagsSettingComponent as any, { settingValue: Stream('["1"]'), label: 'Tags' });
  await settle();
  setting.redraw();

  expect(load).toHaveBeenCalledTimes(1);
  expect(setting).toContainRaw('General');
  expect(setting).not.toContainRaw('Other');
});
