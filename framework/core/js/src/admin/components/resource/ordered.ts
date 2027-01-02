import type ItemList from '../../../common/utils/ItemList';

/** The entries of an item list, in the order `toArray()` puts them. */
export default function ordered<T>(list: ItemList<T>): [string, T][] {
  return Object.entries(list.toObject())
    .sort(([, a], [, b]) => b.priority - a.priority)
    .map(([key, item]) => [key, item.content as T]);
}
