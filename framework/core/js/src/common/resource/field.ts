import Model from '../Model';
import type ItemList from '../utils/ItemList';
import type { Field, InputSpec } from './types';

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value) && !(value instanceof Model) && !(value instanceof Date);
}

export function deepMerge(
  target: Record<string, unknown>,
  source: Record<string, unknown>,
  mergeable: (value: unknown) => value is Record<string, unknown> = isPlainObject
): Record<string, unknown> {
  const out: Record<string, unknown> = { ...target };

  for (const key of Object.keys(source)) {
    const value = source[key];
    out[key] = mergeable(out[key]) && mergeable(value) ? deepMerge(out[key] as Record<string, unknown>, value, mergeable) : value;
  }

  return out;
}

function isMergeable(value: unknown): value is Record<string, unknown> {
  return isPlainObject(value) && !('tag' in value && 'attrs' in value);
}

/**
 * Deep-merge `patch` into the field's input when that is an input spec (e.g. `{ help: … }`), else
 * shallow-merge it into the field itself. Vnodes, models and arrays are replaced, not merged. No-op if
 * the key is absent.
 */
export function patchInput<M extends Model>(fields: ItemList<Field<M>>, key: string, patch: Partial<InputSpec> | Partial<Field<M>>): void {
  if (!fields.has(key)) return;

  const field = fields.get(key);

  if (field.input && typeof field.input === 'object') {
    fields.setContent(key, { ...field, input: deepMerge(field.input, patch as Record<string, unknown>, isMergeable) as InputSpec });
  } else {
    fields.setContent(key, { ...field, ...(patch as Partial<Field<M>>) });
  }
}
