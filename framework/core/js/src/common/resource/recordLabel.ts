import type Model from '../Model';

/** Attributes tried, in order, to name a record. */
export const RECORD_LABEL_ATTRIBUTES: readonly string[] = ['name', 'title', 'label', 'displayName', 'username', 'slug'];

/** The first naming attribute that is a non-empty string, else `#id`. */
export default function recordLabel(model: Model): string {
  for (const key of RECORD_LABEL_ATTRIBUTES) {
    const value = model.attribute<unknown>(key);

    if (typeof value === 'string' && value.trim() !== '') return value;
  }

  return `#${model.id()}`;
}
