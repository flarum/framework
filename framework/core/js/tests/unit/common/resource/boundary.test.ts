import fs from 'fs';
import path from 'path';

const src = path.join(__FLARUM_CORE_DIR__, 'src');
const read = (file: string) => fs.readFileSync(path.join(src, file), 'utf8');

test('common/resource uses no module or translation of a single frontend', () => {
  const files = fs.readdirSync(path.join(src, 'common/resource'), { recursive: true, encoding: 'utf8' }).filter((file) => /\.tsx?$/.test(file));
  const offending = files.flatMap((file) =>
    [...read(`common/resource/${file}`).matchAll(/['"`](?:[^'"`\n]*\/(?:admin|forum)\/|core\.(?:admin|forum)\.)[^'"`\n]*/g)].map(
      ([found]) => `${file}: ${found}`
    )
  );

  expect(files).toContain('ResourceDefinition.ts');
  expect(offending).toEqual([]);
});

test('admin.js leaves the lazy resource modules to their chunks', () => {
  const reached = new Set(['admin/admin.ts']);

  for (const file of reached) {
    for (const [, specifier] of read(file).matchAll(/^(?:import|export)\s+(?!type\b)(?:[^'"]*?\sfrom\s+)?['"](\.[^'"]+)['"]/gm)) {
      const base = path.join(path.dirname(file), specifier);
      const resolved = ['', '.ts', '.tsx', '.js', '/index.ts']
        .map((suffix) => base + suffix)
        .find((candidate) => fs.statSync(path.join(src, candidate), { throwIfNoEntry: false })?.isFile());

      if (!resolved) throw new Error(`${file}: cannot resolve ${specifier}`);

      reached.add(resolved);
    }
  }

  const lazy = [
    'common/resource/inputs/resolvers.ts',
    'common/resource/inputs/fieldsFromDescriptor.ts',
    'common/resource/inputs/filtersFromDescriptor.ts',
    'common/resource/fieldValues.ts',
    'admin/resource/definitions/fieldsAndActions.tsx',
    'admin/components/UserListTable.tsx',
  ];

  expect(reached).toContain('common/resource/ResourceDefinition.ts');
  expect(lazy.filter((file) => reached.has(file) || !fs.existsSync(path.join(src, file)))).toEqual([]);
});
