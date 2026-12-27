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

/** A visible field gets a column when it is sortable or has `ui.column`. */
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

/** Shallow-merge `patch` into the field at `key`, if there is one. */
export function patchField<M extends Model>(fields: ItemList<Field<M>>, key: string, patch: Partial<Field<M>>): void {
  if (!fields.has(key)) return;

  fields.setContent(key, { ...fields.get(key), ...patch });
}

/** Shallow-merge `patch` into the filter at `key`, if there is one. */
export function patchFilter(filters: ItemList<Filter>, key: string, patch: Partial<Filter>): void {
  if (!filters.has(key)) return;

  filters.setContent(key, { ...filters.get(key), ...patch });
}
