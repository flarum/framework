import fs from 'fs';
import path from 'path';

describe('resource import boundary', () => {
  const root = path.join(__FLARUM_CORE_DIR__, 'src', 'common', 'resource');
  const common = path.join(__FLARUM_CORE_DIR__, 'src', 'common');

  function files(dir: string): string[] {
    return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
      const full = path.join(dir, entry.name);

      return entry.isDirectory() ? files(full) : /\.tsx?$/.test(entry.name) ? [full] : [];
    });
  }

  test('has source files', () => {
    expect(files(root).length).toBeGreaterThan(0);
  });

  test('imports only common modules and mithril', () => {
    const offending: string[] = [];

    for (const file of files(root)) {
      const source = fs.readFileSync(file, 'utf8');

      for (const match of source.matchAll(/(?:import|export)[^'"]*?from\s+['"]([^'"]+)['"]/g)) {
        const specifier = match[1];

        if (specifier === 'mithril') continue;

        const resolved = specifier.startsWith('.') ? path.resolve(path.dirname(file), specifier) : null;

        if (!resolved || !resolved.startsWith(common + path.sep)) {
          offending.push(`${path.relative(root, file)}: ${specifier}`);
        }
      }
    }

    expect(offending).toEqual([]);
  });

  test('the admin entry point reaches the default resolvers and the value helpers only through a chunk', () => {
    const chunkOnly = [path.join('inputs', 'resolvers.ts'), 'fieldValues.ts'];
    const source = path.join(__FLARUM_CORE_DIR__, 'src');
    const reached = new Set([path.join(source, 'admin', 'admin.ts')]);

    for (const file of reached) {
      for (const match of fs.readFileSync(file, 'utf8').matchAll(/^(?:import|export)\s+(?!type\b)(?:[^'"]*?\sfrom\s+)?['"](\.[^'"]+)['"]/gm)) {
        const base = path.resolve(path.dirname(file), match[1]);
        const resolved = ['', '.ts', '.tsx', '.js', '/index.ts']
          .map((suffix) => base + suffix)
          .find((candidate) => fs.statSync(candidate, { throwIfNoEntry: false })?.isFile());

        if (!resolved) throw new Error(`${path.relative(source, file)}: cannot resolve ${match[1]}`);

        reached.add(resolved);
      }
    }

    const modules = files(root).map((file) => path.relative(root, file));
    const eager = modules.filter((module) => reached.has(path.join(root, module)));

    expect(modules).toEqual(expect.arrayContaining(chunkOnly));
    expect(eager).toContain('ResourceDefinition.ts');
    expect(eager.filter((module) => chunkOnly.includes(module))).toEqual([]);
  });

  test('uses only core.lib.* translation keys, never core.admin.* or core.forum.*', () => {
    const offending = files(root).flatMap((file) =>
      [...fs.readFileSync(file, 'utf8').matchAll(/['"`](core\.(?:admin|forum)\.[\w.]+)/g)].map((match) => `${path.relative(root, file)}: ${match[1]}`)
    );

    expect(offending).toEqual([]);
  });
});
