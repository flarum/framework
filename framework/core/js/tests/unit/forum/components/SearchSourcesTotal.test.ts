import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';
import DiscussionsSearchSource from '../../../../src/forum/components/DiscussionsSearchSource';
import GlobalDiscussionsSearchSource from '../../../../src/forum/components/GlobalDiscussionsSearchSource';
import GlobalPostsSearchSource from '../../../../src/forum/components/GlobalPostsSearchSource';
import GlobalUsersSearchSource from '../../../../src/forum/components/GlobalUsersSearchSource';
import UsersSearchSource from '../../../../src/forum/components/UsersSearchSource';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

// The search dropdowns show a few matches and no total, and counting every
// match costs more than finding them on a large forum: a text search over the
// discussions, or a name search that reads every user.
describe.each([
  ['DiscussionsSearchSource', 'discussions', () => new DiscussionsSearchSource().search('hello')],
  ['GlobalDiscussionsSearchSource', 'discussions', () => new GlobalDiscussionsSearchSource().search('hello', 5)],
  ['GlobalPostsSearchSource', 'posts', () => new GlobalPostsSearchSource().search('hello', 5)],
  ['GlobalUsersSearchSource', 'users', () => new GlobalUsersSearchSource().search('hello', 5)],
  ['UsersSearchSource', 'users', () => new UsersSearchSource().search('hello')],
])('%s', (name, type, search) => {
  test('searches without counting every match', async () => {
    const find = jest.spyOn(app.store, 'find').mockResolvedValue([] as never);

    await search();

    expect(find).toHaveBeenCalledTimes(1);
    expect(find.mock.calls[0][0]).toBe(type);
    expect((find.mock.calls[0][1] as any).page).toMatchObject({ total: 0 });
  });
});
