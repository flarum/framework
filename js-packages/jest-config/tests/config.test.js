import config from '../index.cjs';

test('an extension’s own module mappings are added to the defaults, and matched first', () => {
  const defaults = Object.keys(config().moduleNameMapper);
  const { moduleNameMapper } = config({ moduleNameMapper: { '^flarum/forum/app$': 'stub' } });

  expect(Object.keys(moduleNameMapper)).toEqual(['^flarum/forum/app$', ...defaults]);
});

test('an extension can replace a default mapping', () => {
  expect(config({ moduleNameMapper: { '^flarum/(.*)$': 'custom' } }).moduleNameMapper['^flarum/(.*)$']).toBe('custom');
});

test('workers are restarted before their heap grows large, unless the extension says otherwise', () => {
  expect(config().workerIdleMemoryLimit).toBe('512MB');
  expect(config({ workerIdleMemoryLimit: '2GB' }).workerIdleMemoryLimit).toBe('2GB');
});
