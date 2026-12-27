import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';
import GlobalUsersSearchSource from '../../../../src/forum/components/GlobalUsersSearchSource';
import User from '../../../../src/common/models/User';

beforeAll(() => bootstrapForum());

it('shows the results of a query typed with capitals', async () => {
  // Matched by something other than its name, so only the response can list it.
  const user = new User({ id: '1', type: 'users', attributes: { username: 'jane', displayName: 'Jane' } });
  jest.spyOn(app.store, 'find').mockResolvedValue([user] as any);

  const source = new GlobalUsersSearchSource();
  await source.search('Bob group:4', 6);

  expect(source.isCached('bob group:4')).toBe(true);
  expect(source.view('Bob group:4')).toHaveLength(1);
});
