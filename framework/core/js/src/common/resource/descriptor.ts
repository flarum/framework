import app from '../app';
import type ResourceSchema from '../models/ResourceSchema';
import type { FieldConstraints, FieldDescriptor, FormMode, RequiredCondition, ResourceDescriptor } from './types';

/**
 * The highest descriptor `schemaVersion` this client understands.
 */
export const SCHEMA_VERSION = 1;

export function isRelation(descriptor: FieldDescriptor | null | undefined): boolean {
  return descriptor?.kind === 'toOne' || descriptor?.kind === 'toMany';
}

/**
 * Whether a value counts as absent, as Laravel's `required` sees it: `null`, `undefined`, a blank
 * string or an empty array. As on the server, only the required rules apply to an absent value.
 */
export function isAbsent(value: unknown): boolean {
  return value === null || value === undefined || (typeof value === 'string' && value.trim() === '') || (Array.isArray(value) && !value.length);
}

const cache = new Map<string, Promise<ResourceDescriptor>>();

/**
 * Find the `resource-schemas` record of a type, memoized per session. Rejects (without the global
 * error alert) on 403 and other failures, and on a `schemaVersion` newer than `SCHEMA_VERSION`; a
 * failed load is not memoized.
 *
 * The descriptor is a copy of the response's attributes, not the stored record's: the store merges
 * a refetch into the attributes object it already holds, so a key the server now omits would
 * survive, and a descriptor handed out earlier would change underneath its user.
 */
export function loadDescriptor(type: string): Promise<ResourceDescriptor> {
  let promise = cache.get(type);

  if (!promise) {
    promise = app.store
      .find<ResourceSchema>('resource-schemas', type, {}, { errorHandler: () => {} })
      .then((schema) => {
        const descriptor = JSON.parse(JSON.stringify(schema.payload.data.attributes)) as ResourceDescriptor;

        if (descriptor.schemaVersion > SCHEMA_VERSION) {
          throw new Error(
            `The "${type}" resource descriptor has schemaVersion ${descriptor.schemaVersion}, but this client supports up to ${SCHEMA_VERSION}.`
          );
        }

        return descriptor;
      })
      .catch((error) => {
        cache.delete(type);
        throw error;
      });

    cache.set(type, promise);
  }

  return promise;
}

/**
 * Forget memoized descriptors (all, or one type).
 */
export function clearDescriptorCache(type?: string): void {
  if (type === undefined) {
    cache.clear();
    paginated.clear();
  } else {
    cache.delete(type);
    paginated.delete(type);
  }
}

const paginated = new Map<string, Promise<boolean>>();

/**
 * Whether `type`'s list endpoint is paginated, memoized per session. A type whose descriptor
 * cannot be loaded counts as paginated, and that answer is kept too, so callers don't request
 * the failing descriptor again on every page.
 */
export function isPaginatedType(type: string): Promise<boolean> {
  let answer = paginated.get(type);

  if (!answer) {
    answer = loadDescriptor(type).then(
      (descriptor) => !!descriptor.pagination,
      () => true
    );
    paginated.set(type, answer);
  }

  return answer;
}

/**
 * Related types whose list endpoint has no fulltext filter, so `filter[q]` would fail: their pickers
 * and relationship filters have no search box unless the input spec asks for one. The code that owns
 * a type registers it at boot, e.g. `UNSEARCHABLE_TYPES.add('tags')`.
 */
export const UNSEARCHABLE_TYPES = new Set<string>();

/**
 * Whether pickers for `type` search by default.
 */
export function isSearchableType(type: string): boolean {
  return !UNSEARCHABLE_TYPES.has(type);
}

export function isWritable(descriptor: FieldDescriptor, mode: FormMode): boolean {
  return !!descriptor.writable?.[mode];
}

/**
 * The field's constraints in `mode`: `constraintsOnUpdate` replaces `constraints` on update.
 */
export function constraintsFor(descriptor: FieldDescriptor, mode: FormMode): FieldConstraints {
  return (mode === 'update' ? descriptor.constraintsOnUpdate : undefined) ?? descriptor.constraints ?? {};
}

const ACCEPTED = ['yes', 'on', '1', 'true'];
const DECLINED = ['no', 'off', '0', 'false'];

/**
 * A value as Laravel compares it in `required_if` / `unless`: booleans match `'1'`/`'true'` and
 * `'0'`/`'false'`, everything else its string form.
 */
function comparable(value: unknown): string[] {
  if (value === true) return ['1', 'true'];
  if (value === false) return ['0', 'false'];
  if (value === null || value === undefined) return [];

  return [String(value)];
}

/**
 * Whether one `requiredWhen` condition holds for the given form values, keyed by field name. A
 * field missing from `values` (hidden, or not in the form) is absent. Presence follows Laravel:
 * not null, not a blank string, not an empty array. A `null` in the `values` of `if` / `unless`
 * matches a null or missing value.
 */
export function conditionHolds(condition: RequiredCondition, values: Record<string, unknown>): boolean {
  const present = (name: string) => !isAbsent(values[name]);
  const [first] = condition.fields;
  const value = comparable(values[first]);
  const matches = (list: string[]) => value.some((item) => list.includes(item.toLowerCase()));
  const equals = () => {
    const list = condition.values ?? [];

    return value.some((item) => list.includes(item)) || (list.includes(null) && (values[first] === null || values[first] === undefined));
  };

  switch (condition.rule) {
    case 'with':
      return condition.fields.some(present);
    case 'withAll':
      return condition.fields.every(present);
    case 'without':
      return !condition.fields.every(present);
    case 'withoutAll':
      return !condition.fields.some(present);
    case 'if':
      return equals();
    case 'unless':
      return !equals();
    case 'ifAccepted':
      return matches(ACCEPTED);
    case 'ifDeclined':
      return matches(DECLINED);
    default:
      return false;
  }
}

/**
 * Whether the field is required in `mode`: unconditionally (`required`), or because one of its
 * `requiredWhen` conditions holds for `values` (the form's current values by field name; omitted
 * means an empty form). `requiredConditional` adds nothing here: the server decides those.
 */
export function isRequired(descriptor: FieldDescriptor, mode: FormMode, values: Record<string, unknown> = {}): boolean {
  if (descriptor.required?.[mode]) return true;

  return (descriptor.requiredWhen?.[mode] ?? []).some((condition) => conditionHolds(condition, values));
}
