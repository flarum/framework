import app from '../app';
import Icon from '../components/Icon';
import humanTime from '../helpers/humanTime';
import type Model from '../Model';
import { isRelation } from './descriptor';
import { RECORD_LABEL_ATTRIBUTES } from './recordLabel';
import ItemList from '../utils/ItemList';
import type { Field, FieldDescriptor, Filter, FilterDescriptor, FilterResolver, InputResolver } from './types';

const TEXTAREA_THRESHOLD = 255;

const empty = (value: unknown): boolean => value === '' || value === null || value === undefined;

/** An empty value is sent as `emptyValue` when one is given and the field is not nullable, else as null. */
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

/** Whether the input offers an empty choice, also where only the server knows if one is accepted. */
export function isClearable(descriptor: FieldDescriptor): boolean {
  return !!(descriptor.nullable || descriptor.requiredConditional);
}

export function valueLabel(value: string, labels: Record<string, string> = {}): string {
  return Object.prototype.hasOwnProperty.call(labels, value) ? labels[value] : value;
}

export function choices(values: string[], labels: Record<string, string> = {}): [string, string][] {
  return values.map((value) => [value, valueLabel(value, labels)]);
}

/**
 * How a related record reads in pickers, filters and chips; `display` is the attribute to try first.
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

/** ISO 8601 to the local `YYYY-MM-DDTHH:mm` a datetime-local input expects. */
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

      // humanTime() clamps future times to "just now": a suspension's end would be "a few seconds ago".
      if (!date.isAfter(dayjs())) return humanTime(date.toDate());

      return m('time', { datetime: date.format(), title: app.translator.formatDateTime(date, 'core.lib.datetime_formats.fullTime') }, date.fromNow());
    },
  };
}

/** `ui.widget` values whose input type has another name in `FormGroup`. */
export const WIDGET_ALIASES: Record<string, string> = { color: 'color-preview' };

/**
 * The default input resolvers. A resolver maps a descriptor to an input spec plus value, serialize and
 * column overrides; returning `null` falls through to the next. Add your own with a higher priority.
 */
export function defaultInputResolvers(): ItemList<InputResolver> {
  const resolvers = new ItemList<InputResolver>();

  resolvers.add(
    'widget',
    (descriptor) => {
      const widget = descriptor.ui?.widget;

      const list = descriptor.kind === 'array';

      if ((descriptor.kind !== 'string' && !list) || typeof widget !== 'string' || widget === '' || widget === 'hidden') return null;

      return {
        input: { type: WIDGET_ALIASES[widget] ?? widget },
        // A widget's input reads a string or a list, never null.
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
 * The default filter resolvers go by the filter's kind, for enum, boolean and relationship also by its
 * same-named field's, else `text`. The value of a `multiple` enum or relationship filter is a comma
 * list. Add your own with a higher priority; returning `null` falls through to the next.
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

/** The two ends of `from..to`; either may be empty. A value without `..` is both ends. */
export function parseRange(value: string): [string, string] {
  if (!value) return ['', ''];

  const at = value.indexOf('..');

  return at === -1 ? [value, value] : [value.slice(0, at), value.slice(at + 2)];
}

export function formatRange(from: string, to: string): string {
  return from === '' && to === '' ? '' : `${from}..${to}`;
}

export function splitList(value: string): string[] {
  return value
    .split(',')
    .map((item) => item.trim())
    .filter((item) => item !== '');
}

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
