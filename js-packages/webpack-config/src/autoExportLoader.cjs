/**
 * Auto Export Loader
 *
 * This loader will automatically pick up all core and extension exports and add them to the registry.
 */

const path = require('path');
const fs = require('fs');
const { parseSync, types: t } = require('@babel/core');
const { validate } = require('schema-utils');
const { getOptions, interpolateName } = require('loader-utils');
const extensionId = require('./extensionId.cjs');

const optionsSchema = {
  type: 'object',
  properties: {
    extension: {
      type: 'string',
    },
  },
};

let namespace;

const defaultExportVariable = '__flarum_default_export__';

/**
 * What a module exports, by the name it is imported by, and the source
 * rewritten so that every export has a local binding. `imported` says that the
 * binding belongs to another module.
 *
 * Two kinds of export are left out. Naming an anonymous function or class
 * declaration through an expression would lose its hoisting, and
 * `export * from` doesn't say what it exports.
 */
function readExports(source, filename) {
  const { program } = parseSync(source, {
    filename,
    babelrc: false,
    configFile: false,
    sourceType: 'module',
    // Without it, `export default (a, b)` is reported as starting at `a`.
    parserOpts: { createParenthesizedExpressions: true },
  });

  const imports = new Set(
    program.body.filter((node) => t.isImportDeclaration(node)).flatMap((node) => node.specifiers.map((specifier) => specifier.local.name))
  );
  const exported = new Map();
  let prepend = '';
  let append = '';
  let insertAt = 0;
  let insert = '';
  let reexports = 0;

  for (const node of program.body) {
    if (t.isExportDefaultDeclaration(node)) {
      const { declaration } = node;

      if (t.isFunctionDeclaration(declaration) || t.isClassDeclaration(declaration)) {
        if (declaration.id) exported.set('default', { local: declaration.id.name, imported: false });
      } else if (t.isIdentifier(declaration)) {
        exported.set('default', { local: declaration.name, imported: imports.has(declaration.name) });
      } else {
        exported.set('default', { local: defaultExportVariable, imported: false });
        prepend = `let ${defaultExportVariable};\n`;
        insertAt = declaration.start;
        insert = ` ${defaultExportVariable} = `;
      }
    } else if (t.isExportNamedDeclaration(node)) {
      if (node.declaration) {
        Object.keys(t.getOuterBindingIdentifiers(node.declaration)).forEach((name) => exported.set(name, { local: name, imported: false }));
      }

      for (const specifier of node.specifiers) {
        const name = specifier.exported.name ?? specifier.exported.value;

        if (!node.source) {
          exported.set(name, { local: specifier.local.name, imported: imports.has(specifier.local.name) });
          continue;
        }

        // `export ... from` creates no binding in this module to register.
        const local = `__flarum_reexport_${reexports++}__`;
        const from = source.slice(node.source.start, node.end).replace(/;$/, '');
        const imported = t.isExportNamespaceSpecifier(specifier)
          ? `* as ${local}`
          : `{ ${source.slice(specifier.local.start, specifier.local.end)} as ${local} }`;

        append += `\nimport ${imported} from ${from};`;
        exported.set(name, { local, imported: true });
      }
    }
  }

  return { source: prepend + source.slice(0, insertAt) + insert + source.slice(insertAt) + append, exported };
}

function addAutoExports(source, pathToModule, moduleName, filename) {
  const { source: rewritten, exported } = readExports(source, filename);

  if (!exported.size) {
    return source;
  }

  // An index.js file is imported by the name of its directory.
  // For an example checkout the `common/extenders/index.js` file.
  const isIndex = moduleName === 'index';
  const id = isIndex ? pathToModule.slice(0, -1) : pathToModule + moduleName;

  // The modules an index passes on often import the index themselves, so they
  // may not have run yet when it does, and reading their exports would throw.
  // A default export can't be read later, so in that case it stays null.
  const isDeferred = ({ imported }) => isIndex && imported;

  const defaultExport = exported.get('default');
  let value;

  // `import Foo from 'flarum/../Foo'` gets the registered value itself, so a
  // default export leaves no room for named ones.
  if (defaultExport) {
    const { local } = defaultExport;

    value = isDeferred(defaultExport) ? `(() => { try { return ${local}; } catch { return null; } })()` : local;
  } else {
    const properties = [...exported].map(([name, binding]) => {
      const key = t.isValidIdentifier(name, false) ? name : JSON.stringify(name);

      return isDeferred(binding) ? `get ${key}() { return ${binding.local}; },` : `${key}: ${binding.local},`;
    });

    value = `{ ${properties.join('')} }`;
  }

  return `${rewritten}\nflarum.reg.add('${namespace}', '${id}', ${value});`;
}

// Custom loader logic
module.exports = function autoExportLoader(source) {
  const options = getOptions(this) || {};

  validate(optionsSchema, options, {
    name: 'Flarum Webpack Loader',
    composerPath: 'Path to the extension composer.json file',
  });

  // Ensure that composer.json is watched for changes
  // so that the loader is run again when composer.json
  // is updated.
  const composerJsonPath = path.resolve(options.composerPath || '../composer.json');
  this.addDependency(composerJsonPath);

  // Get the namespace of the module to be exported
  // the namespace is essentially just the usual extension ID.
  if (!namespace) {
    const composerJson = JSON.parse(fs.readFileSync(composerJsonPath, 'utf8'));

    // Get the value of the 'name' property
    namespace = extensionId(composerJson.name);
  }

  // Get the type of the module to be exported
  const location = interpolateName(this, '[folder]/', {
    context: this.rootContext || this.context,
  });

  // Get the name of module to be exported
  const moduleName = interpolateName(this, '[name]', {
    context: this.rootContext || this.context,
  });

  // Other files in the src directory go through this loader too.
  if (!/\.(mjs|[jt]sx?)$/.test(this.resourcePath)) {
    return source;
  }

  // Don't export low level files. The application classes are the exception:
  // extensions extend them, so they must be reachable through the registry
  // like any other module (flarum/forum/ForumApplication,
  // flarum/admin/AdminApplication).
  if (
    (/(admin|forum)\/$/.test(location) && moduleName !== 'app' && !/(?:Forum|Admin)Application$/.test(moduleName)) ||
    /(compat|ExportRegistry|registry)$/.test(moduleName)
  ) {
    return source;
  }

  // Don't export index.js of common
  if (moduleName === 'index' && location === 'common/') {
    return source;
  }

  // Don't export extend.js of extensions
  if (namespace !== 'core' && /extend$/.test(moduleName)) {
    return source;
  }

  // Get the path of the module to be exported
  // relative to the src directory.
  // Example: src/forum/components/UserCard.js => forum/components/
  const pathToModule = path
    .relative(path.resolve(this.rootContext, 'src'), this.resourcePath)
    .replaceAll(path.sep, '/')
    .replace(/[^/]+$/, '');

  return addAutoExports(source, pathToModule, moduleName, this.resourcePath);
};
