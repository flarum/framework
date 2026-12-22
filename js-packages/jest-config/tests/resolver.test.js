import fs from 'fs';
import os from 'os';
import path from 'path';
import config from '../index.cjs';
import resolver from '../resolver.cjs';

const packageDir = process.cwd();
let root;

function write(file) {
  const target = path.join(root, file);
  fs.mkdirSync(path.dirname(target), { recursive: true });
  fs.writeFileSync(target, '');

  return target;
}

function resolve(request, cwd = 'js') {
  fs.mkdirSync(path.join(root, cwd), { recursive: true });
  process.chdir(path.join(root, cwd));

  return resolver(request, { rootDir: path.join(root, cwd, 'tests'), defaultResolver: (resolved) => resolved });
}

beforeEach(() => {
  root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'flarum-jest-config-')));
});

afterEach(() => {
  process.chdir(packageDir);
  fs.rmSync(root, { recursive: true });
});

test('ext: imports resolve to the source of a vendored extension', () => {
  write('vendor/flarum/tags/js/src/common/models/Tag.ts');

  expect(resolve('ext:flarum/tags/common/models/Tag')).toBe(path.join(root, 'vendor/flarum/tags/js/src/common/models/Tag'));
});

test('vendor/ is found when jest runs from the extension root', () => {
  write('vendor/flarum/tags/js/src/common/models/Tag.ts');

  expect(resolve('ext:flarum/tags/common/models/Tag', '.')).toBe(path.join(root, 'vendor/flarum/tags/js/src/common/models/Tag'));
});

test.each(['links', 'flarum-links', 'flarum-ext-links'])('the package may be called %s', (name) => {
  write(`vendor/acme/${name}/js/src/forum/index.js`);

  const expected = path.join(root, `vendor/acme/${name}/js/src/forum/index`);

  expect(resolve('ext:acme/links/forum/index')).toBe(expected);
  expect(resolve(`ext:acme/${name}/forum/index`)).toBe(expected);
});

test('bundled extensions resolve by package name inside the monorepo', () => {
  const extensions = path.resolve(packageDir, '../../extensions');

  expect(resolve('ext:flarum/tags/common/models/Tag')).toBe(path.join(extensions, 'tags/js/src/common/models/Tag'));
  expect(resolve('ext:flarum/extension-manager/admin/index')).toBe(path.join(extensions, 'package-manager/js/src/admin/index'));
});

test('a monorepo checkout uses its own core and extensions, even when this package belongs to another', () => {
  write('framework/core/js/package.json');
  write('extensions/tags/js/src/common/models/Tag.ts');
  fs.writeFileSync(path.join(root, 'extensions/tags/composer.json'), JSON.stringify({ name: 'flarum/tags' }));

  expect(resolve('ext:flarum/tags/common/models/Tag', 'extensions/flags/js')).toBe(path.join(root, 'extensions/tags/js/src/common/models/Tag'));
  expect(config().globals.__FLARUM_CORE_DIR__).toBe(path.join(root, 'framework/core/js'));
});

test('an extension that is not installed is left to the default resolver', () => {
  expect(resolve('ext:acme/missing/forum/index')).toBe('ext:acme/missing/forum/index');
});

test('other imports are left alone', () => {
  expect(resolve('mithril')).toBe('mithril');
  expect(resolve('./extend')).toBe('./extend');
});

test('bundled extensions with .js sources are ES modules, so that other extensions’ tests can load them', () => {
  const extensions = path.resolve(packageDir, '../../extensions');
  const notModules = fs.readdirSync(extensions).filter((name) => {
    const js = path.join(extensions, name, 'js');

    return (
      fs.existsSync(path.join(js, 'src')) &&
      fs.readdirSync(path.join(js, 'src'), { recursive: true }).some((file) => /\.jsx?$/.test(file)) &&
      JSON.parse(fs.readFileSync(path.join(js, 'package.json'), 'utf8')).type !== 'module'
    );
  });

  expect(notModules).toEqual([]);
});
