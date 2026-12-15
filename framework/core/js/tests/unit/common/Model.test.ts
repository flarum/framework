import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../src/forum/app';
import Model from '../../../src/common/Model';

beforeAll(() => bootstrapForum());

class Client extends Model {}

describe('Model API endpoint', () => {
  const originalRequest = app.request;
  const originalForum = app.forum;
  let requests: any[];

  beforeEach(() => {
    requests = [];

    app.store.models.clients = Client;
    // @ts-ignore - the pieces save() and delete() touch
    app.forum = { attribute: () => 'https://example.com/api' };
    app.request = ((options: any) => {
      requests.push(options);

      return Promise.resolve({ data: { type: 'clients', id: options.body?.data?.id } });
    }) as any;
  });

  afterAll(() => {
    app.request = originalRequest;
    app.forum = originalForum;
  });

  function client(id: string): Client {
    return app.store.pushPayload<Client>({ data: { type: 'clients', id, attributes: {} } });
  }

  test('a plain ID is used as it is', async () => {
    await client('12').delete();

    expect(requests[0].url).toBe('https://example.com/api/clients/12');
  });

  // Unencoded, a browser would resolve the dot segments and send the request elsewhere.
  test.each([
    ['https://app.example.com/../../../../users/1', 'https%3A%2F%2Fapp.example.com%2F..%2F..%2F..%2F..%2Fusers%2F1'],
    ['../users/1', '..%2Fusers%2F1'],
    ['1?include=x#y', '1%3Finclude%3Dx%23y'],
  ])('the ID %s stays one path segment', async (id, encoded) => {
    const model = client(id);

    await model.save({ name: 'Renamed' });
    await model.delete();

    expect(requests.map((request) => [request.method, request.url])).toEqual([
      ['PATCH', 'https://example.com/api/clients/' + encoded],
      ['DELETE', 'https://example.com/api/clients/' + encoded],
    ]);
    expect(new URL(requests[1].url).pathname).toBe('/api/clients/' + encoded);
  });
});
