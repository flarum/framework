# Jest config for Flarum

This package provides a [Jest](https://jestjs.io/) config object to run unit & integration tests on Flarum extensions.

## Usage

- Install the package: `yarn add --dev @flarum/jest-config`
- Add `"type": "module"` to your `package.json`
- Add `"test": "yarn node --experimental-vm-modules $(yarn bin jest)"` to your `package.json` scripts
- Rename `webpack.config.js` to `webpack.config.cjs`
- Create a `jest.config.cjs` file with the following content:

```js
module.exports = require('@flarum/jest-config')();
```

- If you are using TypeScript, create `tsconfig.test.json` with the following content:

```json
{
  "extends": "./tsconfig.json",
  "include": ["tests/**/*"],
  "files": ["../../../node_modules/@flarum/jest-config/shims.d.ts"]
}
```

## Importing other extensions

`ext:<vendor>/<name>/...` imports resolve to that extension's `js/src`, in `vendor/` or in the Flarum monorepo. Install the extension with Composer (`composer require --dev flarum/tags`) and tests can load code that imports it. Its `.js` files only load if its `js/package.json` has `"type": "module"`.

To use a stub instead, add a `moduleNameMapper` entry. Your entries are added to the preset's, and matched before them:

```js
module.exports = require('@flarum/jest-config')({
  moduleNameMapper: {
    '^ext:flarum/tags/(.*)$': '<rootDir>/tests/stubs/tags.js',
  },
});
```

## Memory

Jest's workers restart once they use more than 512 MB between test files, as `--experimental-vm-modules` never frees the modules a test file loaded. Pass `workerIdleMemoryLimit` to change that. Setting it also means Jest always uses workers: pass `--runInBand` to debug tests in a single process.

## Upgrading to 2.3

Version 2.3 runs tests in a current jsdom, which needs Node 22.22.2, 24.15 or 26 (or later releases of those). Some tests may need changes:

- `jest-environment-jsdom` is no longer installed. Remove `testEnvironment: 'jsdom'` and `@jest-environment jsdom` overrides: the preset sets its own environment.
- Pass a custom user agent as `testEnvironmentOptions: { resources: { userAgent: '…' } }`, not `{ userAgent: '…' }`.
- `window.location` can't be replaced or its methods mocked any more. To check for a navigation, spy on `console.error`: `Not implemented: navigation to another Document` is logged, twice for each navigation.
- `window.scrollY` is a getter: mock it with `jest.spyOn(window, 'scrollY', 'get')`.
- `select()` fires its `select` event asynchronously, as browsers do.
- jsdom applies more of the browser's default styles, such as a list's padding, and may write CSS values differently (`80%` as `80% auto`).

If `check-typings` reports that a `NodeListOf` has no `[Symbol.iterator]()`, update `flarum-tsconfig` to 2.0.1.

npm and pnpm also install `@types/jsdom`, whose current versions need TypeScript 5.3. Yarn 1 only warns that it's missing, which is harmless.

## Troubleshooting

### `symbol.charCodeAt is not a function` when a test imports Flarum's source

If Babel fails on a regular expression such as `/[^\p{L}\p{N}]/u` with `TypeError: symbol.charCodeAt is not a function`, your `yarn.lock` holds two copies of `regenerate`. This can happen after upgrading a single package, which keeps the old `regenerate@^1.4.2` entry next to the `regenerate@^1.5.0` that newer Babel releases need.

Delete the `regenerate@^1.4.2` block from `yarn.lock` and run `yarn install`. Both ranges then resolve to one copy.
