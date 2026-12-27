import type Model from '../Model';
import { RECORD_LABEL_ATTRIBUTES } from './recordLabel';
import type ItemList from '../utils/ItemList';
import type { Field, FieldDescriptor, Filter, FilterDescriptor, FilterResolver, InputResolver } from './types';

// These stay in `admin.js`, so that admin extensions can import them statically for their own resolvers.

const empty = (value: unknown): boolean => value === '' || value === null || value === undefined;

/** An empty value is sent as null, or as `emptyValue` when the field is not nullable. */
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

export function valueLabel(value: string, labels: Record<string, string> = {}): string {
  return Object.prototype.hasOwnProperty.call(labels, value) ? labels[value] : value;
}

export function choices(values: string[], labels: Record<string, string> = {}): [string, string][] {
  return values.map((value) => [value, valueLabel(value, labels)]);
}

/** `display` is the attribute to try first. */
export function relatedRecordLabel(model: Model, display?: string): string {
  const keys = display ? [display, ...RECORD_LABEL_ATTRIBUTES] : RECORD_LABEL_ATTRIBUTES;

  for (const key of keys) {
    const value = model.attribute<unknown>(key);

    if (typeof value === 'string' && value.trim() !== '') return value;
    if (key === display && typeof value === 'number') return String(value);
  }

  return String(model.id());
}

/** The local time a `datetime-local` input expects. */
export function toLocalDateTime(value: unknown): string | null {
  if (empty(value)) return null;

  const date = dayjs(new Date(value as string));

  return date.isValid() ? date.format('YYYY-MM-DDTHH:mm') : null;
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

/** Either end may be empty; a value without `..` is both. */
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
