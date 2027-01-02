import { camelCaseToSnakeCase } from '../utils/string';
import type ItemList from '../utils/ItemList';
import type { Field, JsonApiError, ResolvedError } from './types';

function decodeToken(token: string): string {
  return token.replace(/~1/g, '/').replace(/~0/g, '~');
}

/** `/data/attributes/translationMap/a~1b/name` → `['translationMap', 'a/b', 'name']`; null for other pointers. */
export function pointerPath(pointer: string | undefined): string[] | null {
  const match = (pointer ?? '').match(/^\/data\/(attributes|relationships)\/(.+)$/);

  if (!match) return null;

  let path = match[2];

  if (match[1] === 'relationships') {
    path = path.replace(/\/data(\/.*)?$/, '');
  }

  return path.split('/').map(decodeToken);
}

/** An `errorKeys` entry: `errorKey('translationMap', 'a/b')` → `'translationMap/a~1b'`. */
export function errorKey(...segments: string[]): string {
  return segments.map((segment) => segment.replace(/~/g, '~0').replace(/\//g, '~1')).join('/');
}

/** `Extend\Validator` rules answer with column names, hence the snake_case key. */
function claims(key: string, field: Field<any>): string[][] {
  return [[key], [camelCaseToSnakeCase(key)], ...(field.errorKeys ?? []).map((path) => path.split('/').map(decodeToken))];
}

function startsWith(segments: string[], prefix: string[]): boolean {
  return prefix.length <= segments.length && prefix.every((segment, index) => segment === segments[index]);
}

/** A field claims the pointers at or below its key and its `errorKeys`; the longest claim wins, the rest is `'*'`. */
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
