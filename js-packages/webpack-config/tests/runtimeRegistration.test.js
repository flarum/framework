/**
 * @jest-environment node
 */
import { execFileSync } from 'child_process';
import fs from 'fs';
import os from 'os';
import path from 'path';
import vm from 'vm';

let extensionDir;

beforeEach(() => {
  extensionDir = fs.mkdtempSync(path.join(os.tmpdir(), 'flarum-webpack-config-'));
});

afterEach(() => {
  fs.rmSync(extensionDir, { recursive: true, force: true });
});

/**
 * Builds an extension and runs its bundle. The build has a node process of its
 * own because babel-loader's dynamic import fails inside Jest's module sandbox.
 */
function runtimesOf(sources, mode) {
  const files = {
    'composer.json': JSON.stringify({ name: 'acme/flarum-ext-thing' }),
    'js/package.json': JSON.stringify({ name: '@acme/thing', private: true }),
    'js/forum.js': "export * from './src/forum';\n",
    ...sources,
  };

  for (const [file, contents] of Object.entries(files)) {
    fs.mkdirSync(path.dirname(path.join(extensionDir, file)), { recursive: true });
    fs.writeFileSync(path.join(extensionDir, file), contents);
  }

  const script = `
    const webpack = require(${JSON.stringify(require.resolve('webpack'))});
    const config = require(${JSON.stringify(path.resolve(__dirname, '../src/index.cjs'))})();

    webpack({ ...config, mode: ${JSON.stringify(mode)} }, (err, stats) => {
      if (err || stats.hasErrors()) {
        console.error(err || stats.toString('errors-only'));
        process.exit(1);
      }
    });
  `;

  execFileSync(process.execPath, ['-e', script], { cwd: path.join(extensionDir, 'js'), stdio: 'pipe' });

  const runtimes = {};
  const context = {
    module: {},
    document: { currentScript: { tagName: 'SCRIPT', src: 'https://example.com/assets/forum.js' } },
    flarum: { reg: { _webpack_runtimes: runtimes, add() {}, addChunkModule() {}, get: () => ({}) } },
  };
  context.self = context.window = context;
  vm.runInNewContext(fs.readFileSync(path.join(extensionDir, 'js/dist/forum.js'), 'utf8'), context);

  return runtimes;
}

describe.each(['production', 'development'])('a %s build', (mode) => {
  // In production webpack inlines the entry, so running the bundle requires no
  // module.
  test('registers its runtime as it starts, whatever its chunks share with it', () => {
    const runtimes = runtimesOf(
      {
        'js/src/forum/index.js': "export const load = () => import('./heavy');\n",
        'js/src/forum/heavy.js': 'export default () => 1;\n',
      },
      mode
    );

    expect(Object.keys(runtimes)).toEqual(['acme-thing']);
    expect(runtimes['acme-thing'].e).toEqual(expect.any(Function));
    expect(runtimes['acme-thing'].f.j).toEqual(expect.any(Function));
  });

  test('registers no runtime without any lazy chunks', () => {
    expect(runtimesOf({ 'js/src/forum/index.js': 'export const answer = 42;\n' }, mode)).toEqual({});
  });
});
