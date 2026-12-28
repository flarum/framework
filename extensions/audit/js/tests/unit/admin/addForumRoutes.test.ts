import app from 'flarum/admin/app';

import addForumRoutes from '../../../src/admin/addForumRoutes';

describe("the admin's links to the forum", () => {
  const model = (slug: string) => ({ slug: () => slug }) as any;
  const route = {} as any;

  beforeAll(() => {
    Object.assign(app, { route, forum: { attribute: () => 'https://forum.test' } });
    addForumRoutes();
  });

  it.each([
    ['c#', 'https://forum.test/t/c%23'],
    ['why?', 'https://forum.test/t/why%3F'],
    ['100%', 'https://forum.test/t/100%25'],
    ['general', 'https://forum.test/t/general'],
  ])('encode the slug %s', (slug, url) => {
    expect(route.tag(model(slug))).toBe(url);
  });

  it('encode the slugs of discussions and users', () => {
    expect(route.discussion(model('1-c#'))).toBe('https://forum.test/d/1-c%23');
    expect(route.user(model('c#'))).toBe('https://forum.test/u/c%23');
  });
});
