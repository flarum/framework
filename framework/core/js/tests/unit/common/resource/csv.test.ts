import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceListState from '../../../../src/common/resource/ResourceListState';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import { csvCell, exportCsv, toCsv, type ExportColumn } from '../../../../src/common/resource/csv';
import { bootAdmin, descriptor, fd, schemaDocument } from './fixtures';

class Thing extends Model {}

describe('csvCell', () => {
  const circular: Record<string, unknown> = {};
  circular.self = circular;

  test.each([
    ['a missing value', null, '""'],
    ['a falsy value', 0, '"0"'],
    ['quotes and commas', 'he said "a,b"', '"he said ""a,b"""'],
    ['a value that spreadsheets would split at ";"', 'x;=1+1', '"x;=1+1"'],
    ['an object', { a: 1 }, '"{""a"":1}"'],
    ['a vnode', { tag: 'a', attrs: {}, children: ['x'] }, '""'],
    ['an unserializable value', circular, '""'],
  ])('exports %s', (_, value, cell) => {
    expect(csvCell(value)).toBe(cell);
  });

  test.each(['=1+1', '+1', '-1', '@SUM(A1)', '\tx', '\rx', ' =1', '\n=1', -5])('guards the formula %j', (value) => {
    expect(csvCell(value)).toBe(`"'${value}"`);
  });

  test.each(['a=b', ' x', 5])('leaves %j as it is', (value) => {
    expect(csvCell(value)).toBe(`"${value}"`);
  });
});

test('toCsv() guards the header too and ends each line with CRLF', () => {
  expect(toCsv([['a', 1]], ['=x', 'y'])).toBe(`"'=x","y"\r\n"a","1"\r\n`);
});

describe('exportCsv', () => {
  const things = descriptor([fd('name', 'string', { sortable: true }), fd('owner', 'toOne')], {
    sorts: ['name'],
    pagination: { defaultLimit: 20, maxLimit: 2 },
  });

  const columns: [string, ExportColumn<Thing>][] = [
    ['name', { name: 'Name' }],
    ['label', { name: 'Label', csv: (model) => `#${model.id()}` }],
    ['avatar', { name: 'Avatar' }],
    ['owner', { name: 'Owner' }],
  ];

  let find: jest.Mock<any>;
  let list: ResourceListState<Thing>;
  let blobs: Blob[];

  function page(ids: string[], next: boolean) {
    const models = ids.map((id) => new Thing({ type: 'things', id, attributes: { name: `Thing ${id}` } }));

    return Object.assign(models, { payload: { data: [], meta: { page: { total: 3 } }, links: next ? { next: '…' } : {} } });
  }

  function bytes(blob: Blob): Promise<Uint8Array> {
    return new Promise((resolve) => {
      const reader = new FileReader();
      reader.onload = () => resolve(new Uint8Array(reader.result as ArrayBuffer));
      reader.readAsArrayBuffer(blob);
    });
  }

  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  beforeEach(async () => {
    clearDescriptorCache();
    app.request = jest.fn(() => Promise.resolve(schemaDocument(things))) as any;
    await new ResourceDefinition('things').load();

    find = jest.fn((_type: string, params: any) => Promise.resolve(params.page.offset === 0 ? page(['1', '2'], true) : page(['3'], false)));
    jest.spyOn(app.store, 'find').mockImplementation(find as any);

    blobs = [];
    URL.createObjectURL = (blob: Blob) => `blob:${blobs.push(blob)}`;
    URL.revokeObjectURL = () => {};
    jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    window.history.replaceState(null, '', '/admin#/things?sort=-name&q=th');
    list = new ResourceListState<Thing>(new ResourceDefinition<Thing>('things'));
    await list.load();
    find.mockClear();
  });

  afterEach(() => jest.restoreAllMocks());

  test('downloads every page of the current search and sort, with a BOM', async () => {
    const onProgress = jest.fn();

    expect(await exportCsv(list, { columns, onProgress })).toEqual({ rows: 3, truncated: false });

    expect(find.mock.calls).toEqual([
      ['things', { sort: '-name', filter: { q: 'th' }, page: { offset: 0, limit: 2 } }],
      ['things', { sort: '-name', filter: { q: 'th' }, page: { offset: 2, limit: 2 } }],
    ]);
    expect(onProgress).toHaveBeenLastCalledWith(3, 3);
    expect(new TextDecoder('utf-8', { ignoreBOM: true }).decode(await bytes(blobs[0]))).toBe(
      '\uFEFF"Name","Label"\r\n"Thing 1","#1"\r\n"Thing 2","#2"\r\n"Thing 3","#3"\r\n'
    );
  });

  test('stops at maxRows and reports that rows are missing', async () => {
    expect(await exportCsv(list, { columns, maxRows: 1 })).toEqual({ rows: 1, truncated: true });
    expect(new TextDecoder().decode(await bytes(blobs[0]))).toBe('"Name","Label"\r\n"Thing 1","#1"\r\n');
  });

  test('an abort downloads nothing', async () => {
    const controller = new AbortController();
    const pending = exportCsv(list, { columns, signal: controller.signal });
    controller.abort();

    await expect(pending).rejects.toMatchObject({ name: 'AbortError' });
    expect(find).toHaveBeenCalledTimes(1);
    expect(blobs).toEqual([]);
  });
});
