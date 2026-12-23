import app from '../app';
import type ResourceSchema from '../models/ResourceSchema';
import type { FieldDescriptor, FormMode, ResourceDescriptor } from './types';

/**
 * The highest descriptor `schemaVersion` this client understands.
 */
export const SCHEMA_VERSION = 1;

export function isRelation(descriptor: FieldDescriptor | null | undefined): boolean {
  return descriptor?.kind === 'toOne' || descriptor?.kind === 'toMany';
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
