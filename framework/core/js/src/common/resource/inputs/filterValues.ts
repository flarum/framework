import app from '../../app';
import type Model from '../../Model';
import { parseRange } from '../resolvers';

/** Typed into rather than picked; the filter bar debounces them. */
export const TEXT_FILTER_TYPES = ['text', 'search', 'number', 'email', 'url'];

/** `type:id`, failed ones included, so that each is requested once. */
const fetching = new Set<string>();

/** The model of an id from the URL may not be in the store yet. */
export function relatedModel(type: string, id: string): Model | null {
  const model = app.store.getById(type, id);

  if (model || fetching.has(`${type}:${id}`)) return model ?? null;

  fetching.add(`${type}:${id}`);
  app.store.find(type, id).then(
    () => m.redraw(),
    () => {} // An unknown or hidden id stays "Any"; the list still filters by it.
  );

  return null;
}

/** E.g. "2024-01-01 – …". */
export function rangeLabel(value: string): string {
  const [from, to] = parseRange(value);
  const open = app.translator.trans('core.lib.resource.filter.range_open', {}, true);

  if (from === to) return from;

  return app.translator.trans('core.lib.resource.filter.range_value', { from: from || open, to: to || open }, true);
}
