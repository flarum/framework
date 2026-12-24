import app from '../app';
import Icon from '../components/Icon';
import humanTime from '../helpers/humanTime';
import type Model from '../Model';
import { isRelation } from './descriptor';
import { RECORD_LABEL_ATTRIBUTES } from './recordLabel';
import ItemList from '../utils/ItemList';
import type { Field, FieldDescriptor, Filter, FilterDescriptor, FilterResolver, InputResolver } from './types';

/** Strings longer than this get a textarea. */
const TEXTAREA_THRESHOLD = 255;

const empty = (value: unknown): boolean => value === '' || value === null || value === undefined;

/**
 * A field's serializer: a value goes through `convert`; an empty one is sent as `emptyValue` when
 * the field is not nullable and has one (strings: ""), else as null. Only a changed field is
 * serialized, so a cleared non-nullable field reaches the server, whose 422 lands on the field.
 */
export function serializer(
  descriptor: FieldDescriptor,
  convert: (value: any) => unknown = (value) => value,
  emptyValue?: unknown
): Field<any>['serialize'] {
  return (value) => {
    if (!empty(value)) return { [descriptor.name]: convert(value) };

    return { [descriptor.name]: descriptor.nullable || emptyValue === undefined ? null : emptyValue };
  };
}

/** Whether the input offers an empty choice: also where only the server knows if one is accepted. */
export function isClearable(descriptor: FieldDescriptor): boolean {
  return !!(descriptor.nullable || descriptor.requiredConditional);
}

/** A value's own entry in `labels` (the descriptor's server-translated `enumLabels`), else the value. */
export function valueLabel(value: string, labels: Record<string, string> = {}): string {
  return Object.prototype.hasOwnProperty.call(labels, value) ? labels[value] : value;
}

/**
 * `[value, label]` pairs in the given order, labelled by `valueLabel()`.
 */
export function choices(values: string[], labels: Record<string, string> = {}): [string, string][] {
  return values.map((value) => [value, valueLabel(value, labels)]);
}

/**
 * How a related record reads in pickers, filters and chips: its `display` attribute when given and
 * set, else the first non-empty string among `RECORD_LABEL_ATTRIBUTES`, else its id.
 */
export function relatedRecordLabel(model: Model, display?: string): string {
  const keys = display ? [display, ...RECORD_LABEL_ATTRIBUTES] : RECORD_LABEL_ATTRIBUTES;

  for (const key of keys) {
    const value = model.attribute<unknown>(key);

    if (typeof value === 'string' && value.trim() !== '') return value;
    if (key === display && typeof value === 'number') return String(value);
  }

  return String(model.id());
}

function pad(value: number): string {
  return String(value).padStart(2, '0');
}

/**
 * ISO 8601 → the local `YYYY-MM-DDTHH:mm` a datetime-local input expects.
 */
export function toLocalDateTime(value: unknown): string | null {
  if (empty(value)) return null;

  const date = new Date(value as string);

  if (isNaN(date.getTime())) return null;

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function dateColumn(descriptor: FieldDescriptor): Field<any>['column'] {
  return {
    render: (model: Model) => {
      const raw = model.attribute<string | null>(descriptor.name);

      if (!raw) return null;

      const date = dayjs(raw);

      // humanTime() clamps future times to "just now" (it absorbs clock skew on post times), which would
      // turn a date like a suspension end into "a few seconds ago".
      if (!date.isAfter(dayjs())) return humanTime(date.toDate());

      return m('time', { datetime: date.format(), title: app.translator.formatDateTime(date, 'core.lib.datetime_formats.fullTime') }, date.fromNow());
    },
  };
}

/**
 * `ui.widget` values that name an input type by another name: `color` is rendered by
 * `ColorPreviewInput` (FormGroup's `color-preview`).
 */
export const WIDGET_ALIASES: Record<string, string> = { color: 'color-preview' };

/**
 * The default input resolvers, one per field kind. A resolver maps a descriptor to an input spec
 * (rendered by the form's `InputFactory`) plus value/serialize/column overrides. Add your own with a
 * higher priority; a resolver returning `null` falls through.
 */
export function defaultInputResolvers(): ItemList<InputResolver> {
  const resolvers = new ItemList<InputResolver>();

  // The inputs read a string (or a list), so a missing value starts empty; a new record's starts from the default.
  resolvers.add(
    'widget',
    (descriptor) => {
      const widget = descriptor.ui?.widget;

      const list = descriptor.kind === 'array';

      if ((descriptor.kind !== 'string' && !list) || typeof widget !== 'string' || widget === '' || widget === 'hidden') return null;

      return {
        input: { type: WIDGET_ALIASES[widget] ?? widget },
        value: (model) => model?.attribute(descriptor.name) ?? (model?.exists ? null : descriptor.default) ?? (list ? [] : ''),
        serialize: serializer(descriptor, (value) => (descriptor.nullable && value.length === 0 ? null : value), list ? [] : ''),
      };
    },
    60
  );

  resolvers.add(
    'relation',
    (descriptor) => {
      if (!isRelation(descriptor)) return null;

      const type = descriptor.relationship?.types[0];

      if (!type) return { input: false };

      // Without `ui.display` the picker labels records by `relatedRecordLabel()`.
      return {
        input: {
          type: 'relation',
          related: type,
          multiple: descriptor.kind === 'toMany',
          ...(descriptor.ui?.display ? { display: descriptor.ui.display } : {}),
          nullable: isClearable(descriptor),
        },
      };
    },
    50
  );

  resolvers.add(
    'enum',
    (descriptor) => {
      if (descriptor.kind !== 'string' || !descriptor.constraints?.enum) return null;

      return {
        input: { type: 'enum', choices: choices(descriptor.constraints.enum, descriptor.enumLabels), nullable: isClearable(descriptor) },
        serialize: serializer(descriptor, (value) => value, ''),
      };
    },
    40
  );

  resolvers.add(
    'boolean',
    (descriptor) =>
      descriptor.kind === 'boolean'
        ? {
            input: { type: 'switch' },
            column: { render: (model: Model) => (model.attribute(descriptor.name) ? Icon.component({ name: 'fas fa-check' }) : null) },
          }
        : null,
    30
  );

  resolvers.add(
    'number',
    (descriptor) => {
      if (descriptor.kind !== 'integer' && descriptor.kind !== 'number') return null;

      const attrs: Record<string, unknown> = { step: descriptor.kind === 'integer' ? 1 : 'any' };
      if (descriptor.constraints?.minimum !== undefined) attrs.min = descriptor.constraints.minimum;
      if (descriptor.constraints?.maximum !== undefined) attrs.max = descriptor.constraints.maximum;

      return {
        input: { type: 'number', ...attrs },
        serialize: serializer(descriptor, Number),
      };
    },
    30
  );

  resolvers.add(
    'date',
    (descriptor) =>
      descriptor.kind === 'date'
        ? {
            input: { type: 'date' },
            value: (model) => (model?.attribute(descriptor.name) as string | null | undefined)?.slice(0, 10) ?? null,
            serialize: serializer(descriptor),
            column: dateColumn(descriptor),
          }
        : null,
    30
  );

  resolvers.add(
    'datetime',
    (descriptor) =>
      descriptor.kind === 'datetime'
        ? {
            input: { type: 'datetime-local' },
            value: (model) => toLocalDateTime(model?.attribute(descriptor.name)),
            serialize: serializer(descriptor, (value) => new Date(value).toISOString()),
            column: dateColumn(descriptor),
          }
        : null,
    30
  );

  resolvers.add(
    'textarea',
    (descriptor) => {
      const max = descriptor.constraints?.maxLength;

      return descriptor.kind === 'string' && max !== undefined && max > TEXTAREA_THRESHOLD
        ? { input: { type: 'textarea' }, serialize: serializer(descriptor, (value) => value, '') }
        : null;
    },
    20
  );

  resolvers.add(
    'string',
    (descriptor) => {
      if (descriptor.kind !== 'string') return null;

      const format = descriptor.constraints?.format;
      const type = format === 'email' ? 'email' : format === 'uri' ? 'url' : 'text';

      return { input: { type }, serialize: serializer(descriptor, (value) => value, '') };
    },
    10
  );

  // Arrays (and anything unknown) have no default input.
  resolvers.add('fallback', () => ({ input: false }), -100);

  return resolvers;
}

/**
 * The first non-null resolver result by priority. A field with `ui.hidden` gets a column that
 * starts hidden (unless the resolver dropped the column).
 */
export function resolveInput(descriptor: FieldDescriptor, resolvers: ItemList<InputResolver>): Partial<Field<any>> {
  for (const resolver of resolvers.toArray()) {
    const resolved = resolver(descriptor);

    if (resolved) {
      return descriptor.ui?.hidden && resolved.column !== false ? { ...resolved, column: { ...(resolved.column || {}), hidden: true } } : resolved;
    }
  }

  return { input: false };
}

/**
 * The default filter resolvers. The described filter's kind decides (`enum` → `enum`, `boolean` →
 * `tri-state`, `relationship` → `relation`, `date` / `number` → that input, or `range` with
 * `range: true`); a filter that says less falls back to its same-named field, then to `text`. A
 * `multiple` enum or relationship filter gets `multiple: true`: its value is a comma list. Add your
 * own with a higher priority; a resolver returning `null` falls through.
 */
export function defaultFilterResolvers(): ItemList<FilterResolver> {
  const resolvers = new ItemList<FilterResolver>();
  const multiple = (filter: FilterDescriptor) => (filter.multiple ? { multiple: true } : {});

  resolvers.add(
    'enum',
    (filter, descriptor) => {
      const values = filter.kind === 'enum' && filter.enum ? filter.enum : descriptor?.kind === 'string' ? descriptor.constraints?.enum : undefined;

      return values ? { type: 'enum', choices: choices(values, filter.enumLabels ?? descriptor?.enumLabels), ...multiple(filter) } : null;
    },
    40
  );

  resolvers.add('boolean', (filter, descriptor) => (filter.kind === 'boolean' || descriptor?.kind === 'boolean' ? { type: 'tri-state' } : null), 30);

  resolvers.add(
    'relation',
    (filter, descriptor) => {
      const related =
        filter.kind === 'relationship' && filter.related ? filter.related : isRelation(descriptor) ? descriptor!.relationship?.types[0] : undefined;

      if (!related) return null;

      return { type: 'relation', related, ...(descriptor?.ui?.display ? { display: descriptor.ui.display } : {}), ...multiple(filter) };
    },
    30
  );

  resolvers.add(
    'range',
    (filter) => {
      if (filter.kind !== 'date' && filter.kind !== 'number') return null;

      const kind = filter.kind;

      if (filter.range) return { type: 'range', kind, ...(kind === 'number' ? { debounce: true } : {}) };

      return { type: kind };
    },
    20
  );

  resolvers.add('fallback', () => ({ type: 'text' }), -100);

  return resolvers;
}

/**
 * A range filter value `from..to` as its two ends; either may be empty. A value without `..` is
 * an exact value: both ends.
 */
export function parseRange(value: string): [string, string] {
  if (!value) return ['', ''];

  const at = value.indexOf('..');

  return at === -1 ? [value, value] : [value.slice(0, at), value.slice(at + 2)];
}

/**
 * Two range ends as the wire value `from..to`; `''` when both are empty.
 */
export function formatRange(from: string, to: string): string {
  return from === '' && to === '' ? '' : `${from}..${to}`;
}

/**
 * A comma-list filter value as its items, empty ones dropped.
 */
export function splitList(value: string): string[] {
  return value
    .split(',')
    .map((item) => item.trim())
    .filter((item) => item !== '');
}

/**
 * The first non-null filter resolver result by priority.
 */
export function resolveFilterInput(
  filter: FilterDescriptor,
  descriptor: FieldDescriptor | null,
  resolvers: ItemList<FilterResolver>
): Filter['input'] {
  for (const resolver of resolvers.toArray()) {
    const resolved = resolver(filter, descriptor);

    if (resolved) return resolved;
  }

  return { type: 'text' };
}
