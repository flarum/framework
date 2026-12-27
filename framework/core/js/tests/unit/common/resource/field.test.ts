import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import m from 'mithril';
import ItemList from '../../../../src/common/utils/ItemList';
import { patchInput } from '../../../../src/common/resource/field';
import { fieldValue, renderColumn } from '../../../../src/common/resource/fieldValues';
import type { Field } from '../../../../src/common/resource/types';
import { bootAdmin, fd } from './fixtures';

class Thing extends Model {}

describe('field values', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
    app.store.models.categories = Thing;
  });

  test("a relation field's value is the related record, or records, in the store", () => {
    const category = app.store.pushObject({ type: 'categories', id: '7', attributes: {} } as any);
    const identifier = { type: 'categories', id: '7' };
    const thing = app.store.pushObject<Thing>({
      type: 'things',
      id: '1',
      relationships: { category: { data: identifier }, tags: { data: [identifier, { type: 'categories', id: 'unknown' }] } },
    } as any)!;

    expect(fieldValue('category', { label: 'Category', descriptor: fd('category', 'toOne') }, thing)).toBe(category);

    const tags = fieldValue('tags', { label: 'Tags', descriptor: fd('tags', 'toMany') }, thing) as Model[];
    expect(tags.map((tag) => tag.id())).toEqual(['7']);
  });

  test('a cell shows the label of a value, alone or in a list, and a value without one as it is', () => {
    const enumLabels = { live: 'Published', '2': 'Second' };
    const thing = app.store.pushObject<Thing>({
      type: 'things',
      id: '2',
      attributes: { state: 'live', rank: 2, states: ['live', 'draft'], other: 'constructor', none: null },
    } as any)!;
    const cell = (name: string) => renderColumn(name, { label: name, descriptor: fd(name, 'string', { enumLabels }) }, thing);

    expect(['state', 'rank', 'states', 'other', 'none'].map(cell)).toEqual(['Published', 'Second', 'Published, draft', 'constructor', '']);
  });
});

describe('patchInput', () => {
  test('deep-merges into a copy of the input spec, keeping the priority; a vnode is replaced', () => {
    const list = new ItemList<Field<any>>();
    const input = { type: 'text', help: m('a', 'one'), options: { a: 'A' } };
    const help = m('b', 'two');

    list.add('title', { label: 'Title', input }, 20);
    patchInput(list, 'title', { help, options: { b: 'B' } });

    expect(list.get('title').input).toEqual({ type: 'text', help, options: { a: 'A', b: 'B' } });
    expect((list.get('title').input as any).help).toBe(help);
    expect(list.getPriority('title')).toBe(20);
    expect(input.options).toEqual({ a: 'A' });
  });

  test('merges into the field when its input is a function; a missing key is a no-op', () => {
    const list = new ItemList<Field<any>>();
    const input = () => null;
    const when = () => false;

    list.add('custom', { label: 'Custom', input });
    patchInput(list, 'custom', { when });
    patchInput(list, 'missing', { help: 'x' });

    expect(list.get('custom')).toMatchObject({ label: 'Custom', input, when });
    expect(list.has('missing')).toBe(false);
  });
});
