import { jest } from '@jest/globals';
import TabbedPageResolver from '../../../src/admin/resolvers/TabbedPageResolver';

describe('TabbedPageResolver', () => {
  let params: Record<string, unknown>;
  const original = (globalThis as any).m;

  beforeEach(() => {
    (globalThis as any).m = { route: { param: jest.fn(() => params) } };
  });
  afterEach(() => {
    (globalThis as any).m = original;
  });

  test('keeps the page when switching tabs after a forced link', () => {
    const resolver = new TabbedPageResolver(class {} as any, 'basics');

    params = { key: 1 };
    const opened = resolver.makeKey();

    params = { tab: 'home' };
    expect(resolver.makeKey()).toBe(opened);
    expect(resolver.makeKey()).toBe(opened);
  });

  test('recreates the page for another forced link, or other params', () => {
    const resolver = new TabbedPageResolver(class {} as any, 'extension');

    params = { id: 'a', key: 1 };
    const opened = resolver.makeKey();

    params = { id: 'a', key: 2 };
    expect(resolver.makeKey()).not.toBe(opened);

    params = { id: 'b', key: 1 };
    expect(resolver.makeKey()).not.toBe(opened);
  });
});
