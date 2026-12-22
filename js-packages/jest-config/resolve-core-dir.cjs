const path = require('path');
const fs = require('fs');

/**
 * Locate Flarum core's frontend source (its `js` directory).
 *
 * Inside the monorepo, `@flarum/core` resolves as a workspace package. A
 * standalone, Composer-installed extension has no such package; instead core's
 * source is vendored at `vendor/flarum/core/js`. Detect the monorepo case
 * first (so core and the bundled extensions are unaffected) and fall back to
 * the vendored path, so the same config works in both layouts with no setup.
 */
module.exports = function resolveCoreDir(cwd) {
  // A standalone, Composer-installed extension carries core's frontend source
  // at `vendor/flarum/core/js`. Prefer it when present: the extension under
  // test is the authority on where its own core lives, and this is checked
  // relative to the extension (cwd), not to where this package happens to sit.
  //
  // `cwd` is the directory jest runs from — the extension's `js` dir for a
  // typical layout — so look for the vendor path from there and from its
  // parent (extensions keep `vendor/` beside `js/`, not inside it).
  for (const base of [cwd, path.resolve(cwd, '..')]) {
    const vendored = path.resolve(base, 'vendor/flarum/core/js');

    if (fs.existsSync(vendored)) {
      return vendored;
    }
  }

  // An extension in the monorepo uses the checkout it is in. A git worktree may
  // share another checkout's node_modules, where the package lookup would lead.
  const sibling = path.resolve(cwd, '../../../framework/core/js');

  if (fs.existsSync(sibling)) {
    return sibling;
  }

  try {
    // Monorepo (or any install where @flarum/core resolves as a package).
    return path.dirname(require.resolve('@flarum/core/package.json', { paths: [cwd, __dirname] }));
  } catch (e) {
    throw new Error(
      '@flarum/jest-config could not locate Flarum core. Expected a Composer-vendored copy at ' +
        '`vendor/flarum/core/js`, or the `@flarum/core` package (inside the monorepo). Run ' +
        '`composer install` so `flarum/core` is present, then try again.'
    );
  }
};
