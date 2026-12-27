/**
 * @jest-environment node
 */
import { registered } from './compiler.js';

const valueOf = async (name) => {
  const id = `common/exports/${name.replace(/\/index$/, '')}`;
  const entries = (await registered(`src/common/exports/${name}.js`)).filter((entry) => entry.id === id);

  expect(entries).toHaveLength(1);

  return entries[0].value;
};

test('Async and generator functions are registered', async () => {
  const value = await valueOf('asyncFunction');

  expect(Object.keys(value)).toEqual(['load', 'steps', 'other']);
  expect(await value.load()).toBe('loaded');
  expect([...value.steps()]).toEqual([1]);
});

test('Every name in a declaration is registered', async () => {
  expect(await valueOf('severalDeclarations')).toEqual({ first: 1, second: 2, third: 3, fourth: 4, fifth: 5 });
});

test('Renamed exports are registered under the name they are imported by', async () => {
  expect(await valueOf('renamed')).toEqual({ outer: 'inner', $plain: 'plain' });
});

test('An export renamed to default is registered as the default export', async () => {
  expect(await valueOf('renamedDefault')).toBe('inner');
});

test('Renamed exports from another module are registered', async () => {
  const value = await valueOf('renamedFrom');

  expect({ ...value, all: { ...value.all } }).toEqual({ spud: 'potato', franz: 'franz', all: { potato: 'potato', franz: 'franz' } });
});

test('A default export passed on from another module is registered', async () => {
  expect((await valueOf('defaultFrom')).name).toBe('Source');
  expect((await valueOf('defaultAsNamedFrom')).Source.name).toBe('Source');
});

test('Text that looks like an export is not registered', async () => {
  const value = await valueOf('lookalikes');

  expect(Object.keys(value)).toEqual(['real']);
});

test('A parenthesised default export is registered whole', async () => {
  expect(await valueOf('commentedDefault')).toBe(42);
  expect(await valueOf('tightDefault')).toBe(42);
});

test('A comment between the keywords of a default export is left alone', async () => {
  expect(await valueOf('commentedKeywords')).toBe('made');
});

test('Names passed on from another module can be replaced in the registry', async () => {
  const value = await valueOf('renamedFrom');

  value.spud = 'replaced';

  expect(value.spud).toBe('replaced');
});

test('An index module without a default export is registered with its named exports', async () => {
  expect(await valueOf('named/index')).toEqual({ value: 'named' });

  const barrel = await valueOf('barrel/index');

  expect(Object.keys(barrel)).toEqual(['One', 'two']);
  expect(barrel.One.name).toBe('One');
  expect(barrel.two).toBe(2);
});

test('An index module that passes on a default export is registered as it', async () => {
  expect((await valueOf('defaultBarrel/index')).name).toBe('Source');
});

test('An index module can be imported by the modules it exports', async () => {
  const entries = await registered('src/common/exports/cyclic/entry.js');
  const First = entries.find(({ id }) => id === 'common/exports/cyclic/First').value;
  const index = entries.find(({ id }) => id === 'common/exports/cyclic').value;

  expect(index.First).toBe(First);
  expect(new First().second()).toBeInstanceOf(index.Second);
});

test('An index module that passes on a default export still loading registers null instead of throwing', async () => {
  const entries = await registered('src/common/exports/cyclicDefault/Outer.js');
  const Outer = entries.find(({ id }) => id === 'common/exports/cyclicDefault/Outer').value;

  expect(new Outer().inner().outer()).toBeInstanceOf(Outer);
  expect(entries.find(({ id }) => id === 'common/exports/cyclicDefault').value).toBeNull();
});

test('CommonJS files are left as they are', async () => {
  expect(await registered('src/common/exports/common.cjs')).toEqual([]);
});

test('Named exports beside an anonymous default export are registered', async () => {
  expect(await valueOf('anonymousDefault')).toEqual({ helper: 'helper' });
});
