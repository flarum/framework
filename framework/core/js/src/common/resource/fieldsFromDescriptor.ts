import type Model from '../Model';
import ItemList from '../utils/ItemList';
import { isWritable } from './descriptor';
import { resolveInput } from './resolvers';
import type { Field, FieldColumn, FieldDescriptor, Filter, InputResolver, ResourceDescriptor } from './types';

function column<M extends Model>(descriptor: FieldDescriptor, resolved: Partial<Field<M>>): Field<M>['column'] {
  const hint = descriptor.ui?.column;

  if (descriptor.visible === false || hint === false || resolved.column === false) return false;
  if (hint === undefined && !descriptor.sortable) return false;

  const fieldColumn: FieldColumn<M> = { ...(resolved.column || {}) };

  if (descriptor.sortable) fieldColumn.sort = descriptor.name;
  if (typeof hint === 'number') fieldColumn.priority = hint;
  if (descriptor.ui?.hidden) fieldColumn.hidden = true;

  return fieldColumn;
}

/**
 * Turn a descriptor into the keyed field registry. The input comes from the
 * first matching resolver (or the given function, e.g. `definition.fieldInput()`) and is kept when
 * the field is writable on create or update and its `ui.widget` is not `'hidden'`; another `ui.widget` value names the input type (see the `widget`
 * resolver) and `ui.placeholder` becomes the input's placeholder. A column is shown for a visible
 * field that is sortable (sorting by its name) or has `ui.column`; a numeric `ui.column` is the
 * column's priority, `false` hides it, and `ui.hidden` starts it hidden. Fields are ordered by
 * `ui.priority` (higher first; absent counts as 0), then in declaration order.
 */
export function fieldsFromDescriptor<M extends Model>(
  resource: ResourceDescriptor,
  resolvers: ItemList<InputResolver> | ((descriptor: FieldDescriptor) => Partial<Field<M>> | null)
): ItemList<Field<M>> {
  const fields = new ItemList<Field<M>>();
  const count = resource.fields.length;
  const ordered = [...resource.fields].sort((first, second) => (second.ui?.priority ?? 0) - (first.ui?.priority ?? 0));

  ordered.forEach((descriptor, index) => {
    const resolved = (typeof resolvers === 'function' ? resolvers(descriptor) : resolveInput(descriptor, resolvers)) ?? { input: false };
    const editable = descriptor.ui?.widget !== 'hidden' && (isWritable(descriptor, 'create') || isWritable(descriptor, 'update'));

    let input = editable ? (resolved.input ?? false) : false;
    const placeholder = descriptor.ui?.placeholder;

    if (input && typeof input === 'object' && typeof placeholder === 'string' && input.placeholder === undefined) {
      input = { ...input, placeholder };
    }

    const field: Field<M> = {
      label: descriptor.label,
      ...resolved,
      input,
      column: column(descriptor, resolved),
      descriptor,
    };

    fields.add(descriptor.name, field, (count - index) * 10);
  });

  return fields;
}

/**
 * Shallow-merge `patch` into the field at `key`. No-op if the key is absent.
 */
export function patchField<M extends Model>(fields: ItemList<Field<M>>, key: string, patch: Partial<Field<M>>): void {
  if (!fields.has(key)) return;

  fields.setContent(key, { ...fields.get(key), ...patch });
}

/**
 * Shallow-merge `patch` into the filter at `key`. No-op if the key is absent.
 */
export function patchFilter(filters: ItemList<Filter>, key: string, patch: Partial<Filter>): void {
  if (!filters.has(key)) return;

  filters.setContent(key, { ...filters.get(key), ...patch });
}
