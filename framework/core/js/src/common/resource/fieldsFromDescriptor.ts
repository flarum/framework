import type Model from '../Model';
import type ItemList from '../utils/ItemList';
import type { Field, Filter } from './types';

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
