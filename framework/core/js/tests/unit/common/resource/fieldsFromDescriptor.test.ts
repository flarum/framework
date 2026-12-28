import { jest } from '@jest/globals';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import ItemList from '../../../../src/common/utils/ItemList';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import { patchField, patchFilter } from '../../../../src/common/resource/fieldsFromDescriptor';
import { fieldsFromDescriptor } from '../../../../src/common/resource/inputs/fieldsFromDescriptor';
import { defaultInputResolvers } from '../../../../src/common/resource/inputs/resolvers';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import type { FieldDescriptor, Filter } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, schemaDocument } from './fixtures';

const fieldsOf = (...fields: FieldDescriptor[]) => fieldsFromDescriptor(descriptor(fields), defaultInputResolvers());
const single = (kind: FieldDescriptor['kind'], extra: Partial<FieldDescriptor> = {}) => fieldsOf(fd('x', kind, extra)).get('x');

beforeAll(() => bootAdmin());

describe('the input of a field', () => {
  test.each<[string, FieldDescriptor['kind'], Partial<FieldDescriptor>, unknown]>([
    ['a string', 'string', { constraints: { maxLength: 120 } }, { type: 'text' }],
    ['a long string', 'string', { constraints: { maxLength: 65535 } }, { type: 'textarea' }],
    ['a URL', 'string', { constraints: { format: 'uri' } }, { type: 'url' }],
    ['an email address', 'string', { constraints: { format: 'email' } }, { type: 'email' }],
    ['an integer', 'integer', { constraints: { minimum: 0, maximum: 10 } }, { type: 'number', min: 0, max: 10, step: 1 }],
    ['a number', 'number', {}, { type: 'number', step: 'any' }],
    ['a boolean', 'boolean', {}, { type: 'switch' }],
    ['a date', 'date', {}, { type: 'date' }],
    ['a datetime', 'datetime', {}, { type: 'datetime-local' }],
    ['an array', 'array', {}, false],
    [
      'an enum',
      'string',
      { constraints: { enum: ['2', '1'] }, enumLabels: { 1: 'One' }, nullable: false },
      {
        type: 'enum',
        choices: [
          ['2', '2'],
          ['1', 'One'],
        ],
        nullable: false,
      },
    ],
    ['enum labels without an enum', 'string', { enumLabels: { draft: 'Draft' } }, { type: 'text' }],
    ['a relation without a type', 'toOne', { relationship: { types: [] } }, false],
    [
      'a to-one relation',
      'toOne',
      { relationship: { types: ['categories'] } },
      { type: 'relation', related: 'categories', multiple: false, nullable: true },
    ],
    [
      'a to-many relation with ui.display',
      'toMany',
      { relationship: { types: ['groups'] }, ui: { display: 'nameSingular' } },
      { type: 'relation', related: 'groups', multiple: true, display: 'nameSingular', nullable: true },
    ],
    ['ui.widget "color"', 'string', { ui: { widget: 'color' } }, { type: 'color-preview' }],
    ["an extension's ui.widget", 'string', { constraints: { maxLength: 500 }, ui: { widget: 'markdown' } }, { type: 'markdown' }],
    ['an array with ui.widget', 'array', { ui: { widget: 'my-picker' } }, { type: 'my-picker' }],
    ['ui.widget on another kind', 'boolean', { ui: { widget: 'color' } }, { type: 'switch' }],
    ['ui.widget "hidden"', 'string', { ui: { widget: 'hidden' } }, false],
    ['ui.placeholder', 'string', { ui: { placeholder: 'e.g. Mods' } }, { type: 'text', placeholder: 'e.g. Mods' }],
    ['a read-only field', 'string', { writable: undefined }, false],
    ['a create-only field that is never sent back', 'string', { writable: { create: true }, visible: false }, { type: 'text' }],
  ])('%s', (_, kind, extra, input) => {
    expect(single(kind, extra).input).toEqual(input);
  });
});

describe('the column of a field', () => {
  test.each<[string, Partial<FieldDescriptor>, unknown]>([
    ['none by default', {}, false],
    ['a sortable field sorts by its name', { sortable: true }, { sort: 'x' }],
    ['ui.column', { ui: { column: true } }, {}],
    ['ui.column as priority', { ui: { column: 90 } }, { priority: 90 }],
    ['ui.column false', { sortable: true, ui: { column: false } }, false],
    ['ui.hidden', { ui: { column: true, hidden: true } }, { hidden: true }],
    ['a value that is never sent', { visible: false, sortable: true, ui: { column: true } }, false],
  ])('%s', (_, extra, column) => {
    expect(single('string', extra).column).toEqual(column);
  });

  test('a future date reads as future, not as "just now"', () => {
    const column = single('datetime', { ui: { column: true } }).column as any;
    const text = (days: number) => {
      const date = new Date(Date.now() + days * 24 * 60 * 60 * 1000).toISOString();

      return mq({ view: () => column.render({ attribute: () => date }) }).rootEl.textContent;
    };

    expect(text(14)).toBe('in 14 days');
    expect(text(-3)).toBe('3 days ago');
  });
});

describe('the value of a field', () => {
  test.each<[FieldDescriptor['kind'], Partial<FieldDescriptor>, unknown, unknown]>([
    ['string', { nullable: true }, '', null],
    ['string', { nullable: false }, '', ''],
    ['integer', { nullable: false }, '', null],
    ['integer', {}, '3', 3],
    ['string', { ui: { widget: 'color' } }, '', null],
    ['array', { nullable: false, ui: { widget: 'my-picker' } }, ['a'], ['a']],
    ['array', { nullable: false, ui: { widget: 'my-picker' } }, null, []],
    ['array', { nullable: true, ui: { widget: 'my-picker' } }, [], null],
  ])('%s %j: %j is sent as %j', (kind, extra, value, sent) => {
    expect(single(kind, extra).serialize!(value)).toEqual({ x: sent });
  });

  test('a widget starts from an empty string or list, not from null', () => {
    expect(single('string', { ui: { widget: 'color' } }).value!(null)).toBe('');
    expect(single('array', { ui: { widget: 'my-picker' } }).value!(null)).toEqual([]);
  });

  test('a datetime is edited in local time and sent as ISO 8601', () => {
    const iso = new Date(2026, 0, 2, 3, 4).toISOString();
    const field = single('datetime');
    const edited = (value: string) => field.value!({ attribute: () => value } as any);

    expect(edited(iso)).toBe('2026-01-02T03:04');
    expect(edited('nope')).toBeNull();
    expect(field.serialize!('2026-01-02T03:04')).toEqual({ x: iso });
  });
});

test('fields come by ui.priority, then in declaration order', () => {
  const fields = fieldsOf(
    fd('a', 'string'),
    fd('b', 'string', { ui: { priority: -1 } }),
    fd('c', 'string', { ui: { priority: 10 } }),
    fd('d', 'string'),
    fd('e', 'string', { ui: { priority: 10 } })
  );

  expect(fields.toArray().map((field) => field.descriptor!.name)).toEqual(['c', 'e', 'a', 'd', 'b']);
});

test('patchField() and patchFilter() replace the given keys only and skip an absent field or filter', () => {
  const fields = fieldsOf(fd('url', 'string', { sortable: true }));
  const filters = new ItemList<Filter>().add('type', { label: 'Type', input: { type: 'text' }, negatable: true });
  const column = { render: () => 'link' };

  patchField(fields, 'url', { column });
  patchField(fields, 'missing', { label: 'x' });
  patchFilter(filters, 'type', { label: 'Kind' });
  patchFilter(filters, 'missing', { label: 'x' });

  const { descriptor: _, serialize, ...url } = fields.get('url');
  expect(url).toEqual({ label: 'Url', input: { type: 'text' }, column });
  expect(filters.get('type')).toEqual({ label: 'Kind', input: { type: 'text' }, negatable: true });
  expect([fields.has('missing'), filters.has('missing')]).toEqual([false, false]);
});

describe('ResourceDefinition', () => {
  const things = (capabilities = { list: true, create: true }) => {
    clearDescriptorCache();
    app.request = jest.fn(() => Promise.resolve(schemaDocument(descriptor([fd('title', 'string'), fd('note', 'string')], { capabilities })))) as any;

    return new ResourceDefinition('things');
  };

  test.each(['fields', 'formInputs', 'filterInputs', 'inputResolvers', 'filterResolvers'] as const)('%s() needs load() first', async (method) => {
    const definition = things();

    expect(() => definition[method]()).toThrow(/load\(\)/);
    await definition.load();
    expect(() => definition[method]()).not.toThrow();
  });

  test('fieldInput() can decide a field and leave the rest to the resolvers', async () => {
    class OverrideDefinition extends ResourceDefinition {
      fieldInput(field: FieldDescriptor) {
        return field.name === 'title' ? { input: { type: 'textarea' } } : super.fieldInput(field);
      }
    }
    things();

    const fields = (await new OverrideDefinition('things').load()).fields();

    expect(fields.get('title').input).toEqual({ type: 'textarea' });
    expect(fields.get('note').input).toEqual({ type: 'text' });
  });

  test('there are no filters and nothing to create before load(), then the capability decides', async () => {
    expect(things().filters().isEmpty()).toBe(true);
    expect(things().canCreate()).toBe(false);
    expect((await things().load()).canCreate()).toBe(true);
    expect((await things({ list: true, create: false }).load()).canCreate()).toBe(false);
  });
});
