import app from '../app';
import type ResourceSchema from '../models/ResourceSchema';
import type { FieldDescriptor, FormMode, ResourceDescriptor } from './types';

/** The highest descriptor version this client understands. */
export const SCHEMA_VERSION = 1;

export function isRelation(descriptor: FieldDescriptor | null | undefined): boolean {
  return descriptor?.kind === 'toOne' || descriptor?.kind === 'toMany';
}

const cache = new Map<string, Promise<ResourceDescriptor>>();

/** Copied, because the store merges a refetch into the record and would keep a key the server now omits. */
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

/** A type whose descriptor fails counts as paginated, so that a picker does not request it for every page. */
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

/** Types without a fulltext filter, where `filter[q]` would fail. Add yours at boot. */
export const UNSEARCHABLE_TYPES = new Set<string>();

export function isSearchableType(type: string): boolean {
  return !UNSEARCHABLE_TYPES.has(type);
}

export function isWritable(descriptor: FieldDescriptor, mode: FormMode): boolean {
  return !!descriptor.writable?.[mode];
}
