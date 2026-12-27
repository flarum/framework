import app from '../app';
import Model from '../Model';
import { isRelation } from './descriptor';
import { deepMerge } from './field';
import { relatedRecordLabel, valueLabel } from './resolvers';

import type Mithril from 'mithril';
import type { ModelIdentifier } from '../Model';
import type { Field, SaveData } from './types';

// Import this only from modules in a chunk, to keep it out of `admin.js`.

/** The related model(s) as currently held in the store. */
export function relatedValue(model: Model | null, key: string, many: boolean): Model | Model[] | null {
  const data = model?.data.relationships?.[key]?.data as ModelIdentifier | ModelIdentifier[] | undefined;
  const find = (identifier: ModelIdentifier) => app.store.getById(identifier.type, identifier.id) ?? null;

  if (many) {
    return (Array.isArray(data) ? data : []).map(find).filter(Boolean) as Model[];
  }

  return data && !Array.isArray(data) ? find(data) : null;
}

export function fieldValue<M extends Model>(key: string, field: Field<M>, model: M | null): unknown {
  if (field.value) {
    return field.value(model);
  }

  if (isRelation(field.descriptor)) {
    return relatedValue(model, key, field.descriptor!.kind === 'toMany');
  }

  return model?.attribute(key) ?? null;
}

export function fieldSave<M extends Model>(key: string, field: Field<M>, value: unknown, initial?: unknown): SaveData {
  if (field.serialize) {
    return field.serialize(value, initial);
  }

  if (isRelation(field.descriptor)) {
    return { relationships: { [key]: value as Model | Model[] | null } };
  }

  return { [key]: value };
}

/**
 * Deep-merge save data, e.g. several relations into one `relationships` object. Models, arrays and
 * dates are replaced, not merged.
 */
export function mergeSaveData(...parts: SaveData[]): SaveData {
  return parts.reduce<Record<string, unknown>>((merged, part) => deepMerge(merged, part), {}) as SaveData;
}

/** A comparable form of a field value: models become identifiers, `''` and `undefined` become null. */
export function snapshot(value: unknown): string {
  return JSON.stringify(value ?? null, (_key, member) => {
    if (member instanceof Model) return { type: member.data.type, id: member.id() };
    if (member === '' || member === undefined) return null;

    return member;
  });
}

/** A column's cell, as text unless the column renders it itself. */
export function renderColumn<M extends Model>(key: string, field: Field<M>, model: M): Mithril.Children {
  if (field.column && field.column.render) {
    return field.column.render(model);
  }

  const value = fieldValue(key, field, model);
  const display = field.descriptor?.ui?.display;
  const text = (item: unknown): string => {
    if (item instanceof Model) return relatedRecordLabel(item, display);
    if (item === null || item === undefined) return '';
    if (typeof item === 'object') return JSON.stringify(item);

    return valueLabel(String(item), field.descriptor?.enumLabels);
  };

  return Array.isArray(value) ? value.map(text).join(', ') : text(value);
}
