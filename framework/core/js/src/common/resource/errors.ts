import { camelCaseToSnakeCase } from '../utils/string';
import type ItemList from '../utils/ItemList';
import type { Field, JsonApiError, ResolvedError } from './types';

function decodeToken(token: string): string {
  return token.replace(/~1/g, '/').replace(/~0/g, '~');
}

/**
 * The decoded segments of a `source.pointer` below `/data/attributes` or `/data/relationships`, without
 * a relationship's `/data` tail; null for any other pointer.
 *
 * `/data/attributes/translationMap/a~1b/name` → `['translationMap', 'a/b', 'name']`.
 */
export function pointerPath(pointer: string | undefined): string[] | null {
  const match = (pointer ?? '').match(/^\/data\/(attributes|relationships)\/(.+)$/);

  if (!match) return null;

  let path = match[2];

  if (match[1] === 'relationships') {
    path = path.replace(/\/data(\/.*)?$/, '');
  }

  return path.split('/').map(decodeToken);
}

/**
 * An `errorKeys` entry from plain segments, each escaped as a JSON pointer token.
 *
 * `errorKey('translationMap', 'a/b', 'name')` → `'translationMap/a~1b/name'`.
 */
export function errorKey(...segments: string[]): string {
  return segments.map((segment) => segment.replace(/~/g, '~0').replace(/\//g, '~1')).join('/');
}

/** `Extend\Validator` rules answer with column names, hence the snake_case key. */
function claims(key: string, field: Field<any>): string[][] {
  const paths = new Set([key, camelCaseToSnakeCase(key)]);

  return [...[...paths].map((path) => [path]), ...(field.errorKeys ?? []).map((path) => path.split('/').map(decodeToken))];
}

function startsWith(segments: string[], prefix: string[]): boolean {
  return prefix.length <= segments.length && prefix.every((segment, index) => segment === segments[index]);
}

/**
 * Map JSON:API errors onto field keys through their `source.pointer`. A field claims the pointers at or
 * below its key, its snake_case key and its `errorKeys`; the longest claim of all fields wins. `path`
 * is the rest of the pointer below the claim. Unmatched errors land on `'*'`. Pass only the fields that
 * have an input.
 */
export function mapErrors(errors: JsonApiError[], fields: ItemList<Field<any>>): Record<string, ResolvedError[]> {
  const claimed = Object.entries(fields.toObject()).flatMap(([key, item]) => claims(key, item.content as Field<any>).map((path) => ({ key, path })));
  const mapped: Record<string, ResolvedError[]> = {};

  for (const error of errors) {
    const pointer = error.source?.pointer;
    const segments = pointerPath(pointer) ?? [];
    let best: { key: string; path: string[] } | null = null;

    for (const claim of claimed) {
      if (startsWith(segments, claim.path) && (!best || claim.path.length > best.path.length)) best = claim;
    }

    const resolved: ResolvedError = { message: error.detail ?? error.title ?? '', error };
    const rest = best ? segments.slice(best.path.length) : [];

    if (rest.length) resolved.path = rest.join('/');
    if (pointer !== undefined) resolved.pointer = pointer;

    (mapped[best?.key ?? '*'] ??= []).push(resolved);
  }

  return mapped;
}
