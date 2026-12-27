const path = require('path');
const fs = require('fs');
const resolveCoreDir = require('./resolve-core-dir.cjs');

// The same shape webpack's externals accept: the package's `flarum-` or
// `flarum-ext-` prefix is optional in an import.
const EXT_IMPORT = /^ext:([^/]+)\/(?:flarum-(?:ext-)?)?([^/]+)\/(.+)$/;

const bundled = new Map();

/**
 * The monorepo's extensions by package name, which the directory name doesn't
 * always match (`flarum/extension-manager` lives in `package-manager`).
 */
function bundledExtensions(cwd) {
  const root = path.resolve(resolveCoreDir(cwd), '../../../extensions');

  if (!bundled.has(root)) {
    const manifests = (fs.existsSync(root) ? fs.readdirSync(root) : [])
      .map((dir) => path.join(root, dir, 'composer.json'))
      .filter((manifest) => fs.existsSync(manifest));

    bundled.set(root, new Map(manifests.map((manifest) => [JSON.parse(fs.readFileSync(manifest, 'utf8')).name, path.dirname(manifest)])));
  }

  return bundled.get(root);
}

function extensionSource(cwd, vendor, name) {
  const vendored = [cwd, path.dirname(cwd)].flatMap((base) =>
    [name, `flarum-${name}`, `flarum-ext-${name}`].map((dir) => path.join(base, 'vendor', vendor, dir))
  );

  return [...vendored, bundledExtensions(cwd).get(`${vendor}/${name}`)]
    .filter(Boolean)
    .map((dir) => path.join(dir, 'js/src'))
    .find((dir) => fs.existsSync(dir));
}

// Not a `moduleNameMapper` entry, because Jest uses the first that matches: a
// default would win over any that an extension appends to this config.
module.exports = (request, options) => {
  const [, vendor, name, modulePath] = EXT_IMPORT.exec(request) || [];
  const source = vendor && extensionSource(process.cwd(), vendor, name);

  return options.defaultResolver(source ? path.join(source, modulePath) : request, options);
};
