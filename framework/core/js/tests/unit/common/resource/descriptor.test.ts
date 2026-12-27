import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import { SCHEMA_VERSION, clearDescriptorCache, loadDescriptor } from '../../../../src/common/resource/descriptor';
import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, schemaDocument } from './fixtures';

describe('loadDescriptor', () => {
  const serve = (served: ResourceDescriptor) => (app.request = jest.fn(async () => schemaDocument(served)) as any) as jest.Mock;

  beforeAll(() => bootAdmin());
  beforeEach(() => clearDescriptorCache());

  test('requests a type once per session, without the global error alert', async () => {
    const things = descriptor([fd('a', 'string')]);
    const request = serve(things);

    const first = await loadDescriptor('things');

    expect(first).toEqual(things);
    expect(await loadDescriptor('things')).toBe(first);
    expect(request.mock.calls).toEqual([
      [expect.objectContaining({ method: 'GET', url: 'https://example.test/api/resource-schemas/things', errorHandler: expect.any(Function) })],
    ]);
  });

  test('requests again after a failure', async () => {
    serve(descriptor([])).mockImplementationOnce(() => Promise.reject({ status: 403 }));

    await expect(loadDescriptor('things')).rejects.toEqual({ status: 403 });
    await expect(loadDescriptor('things')).resolves.toMatchObject({ schemaVersion: SCHEMA_VERSION });
  });

  test('rejects a descriptor newer than the client supports', async () => {
    serve(descriptor([], { schemaVersion: SCHEMA_VERSION + 1 }));

    await expect(loadDescriptor('things')).rejects.toThrow(/schemaVersion/);
  });

  test('a refetch keeps no key the server now omits and leaves a descriptor handed out earlier alone', async () => {
    serve(descriptor([fd('a', 'string')], { defaultSort: '-joinedAt' }));
    const earlier = await loadDescriptor('things');

    clearDescriptorCache('things');
    serve(descriptor([fd('b', 'string')]));
    const fresh = await loadDescriptor('things');

    expect(fresh.defaultSort).toBeUndefined();
    expect(earlier.fields.map((field) => field.name)).toEqual(['a']);
  });
});
