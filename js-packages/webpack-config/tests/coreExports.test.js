/**
 * @jest-environment node
 */
import { registered as registeredIn } from './compiler.js';

// The loader keeps the first namespace it reads, so core's needs a test file of its own.
const registered = (fixture) => registeredIn(fixture, { composerPath: '../../framework/core/composer.json' });

test.each(['forum/ForumApplication', 'admin/AdminApplication'])('%s is registered', async (id) => {
  const [entry, ...rest] = await registered(`src/${id}.js`);

  expect(rest).toEqual([]);
  expect(entry.id).toBe(id);
  expect(entry.value.name).toBe(id.split('/')[1]);
});

test('Other files directly in the forum and admin directories are not registered', async () => {
  expect(await registered('src/forum/routes.js')).toEqual([]);
  expect(await registered('src/forum/CustomForumApplication.js')).toEqual([]);
});
