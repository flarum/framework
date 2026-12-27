import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import RequestError from 'flarum/common/utils/RequestError';
import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';

import TagsPage from '../../../src/forum/components/TagsPage';
import Tag from '../../../src/common/models/Tag';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  (app.store.models as any).tags = Tag;
  (app.route as any).tag = () => '/t/general';
});

afterEach(() => jest.restoreAllMocks());

async function content(response: () => Promise<unknown>) {
  app.tagList = { load: jest.fn(response) } as any;

  class ContentOnly extends TagsPage {
    view() {
      return m('div', this.contentItems().toArray());
    }
  }

  const page = mq(ContentOnly as any, {});
  expect(page).toHaveElement('.LoadingIndicator');

  // Jest fails the test if a rejection goes unhandled, which Node reports late.
  await new Promise((resolve) => setTimeout(resolve, 10));
  page.redraw();

  return page;
}

describe('TagsPage', () => {
  it('shows the error when the tags fail to load, instead of loading forever', async () => {
    const error = new RequestError(404, '{}', { url: '/api/tags' } as any, {} as any);
    error.alert = { type: 'error', content: 'The requested resource was not found.' };

    const page = await content(() => Promise.reject(error));

    expect(page).not.toHaveElement('.LoadingIndicator');
    expect(page).not.toHaveElement('.TagTiles');
    expect(page).toHaveElement('.Placeholder');
    expect(page).toContainRaw('The requested resource was not found.');
  });

  it('shows the tags when they load', async () => {
    app.store.pushPayload({ data: [{ type: 'tags', id: '1', attributes: { name: 'General', slug: 'general', position: 0 } }] } as any);

    const page = await content(() => Promise.resolve([]));

    expect(page).toHaveElement('.TagTile');
    expect(page).not.toHaveElement('.Placeholder');
  });
});
