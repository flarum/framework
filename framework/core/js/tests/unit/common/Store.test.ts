import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '@flarum/core/src/forum/app';
import m from 'mithril';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

let params: any;
const originalRequest = app.request;

beforeEach(() => {
  params = undefined;

  app.request = ((options: any) => {
    params = options.params;

    return Promise.resolve({ data: [], links: {}, meta: {} });
  }) as any;
});

afterAll(() => {
  app.request = originalRequest;
});

describe('Store.find sparse fieldsets', () => {
  test('a list request sends each fieldset under its resource type', async () => {
    await app.store.find('users', { fields: { users: 'username,avatarUrl' } });

    expect(m.buildQueryString(params)).toBe('fields%5Busers%5D=username%2CavatarUrl');
  });

  test('a single resource request sends each fieldset under its resource type', async () => {
    await app.store.find('users', '1', { fields: { users: 'username' } });

    expect(m.buildQueryString(params)).toBe('fields%5Busers%5D=username');
  });
});
