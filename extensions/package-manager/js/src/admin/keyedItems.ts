import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

/** Keyed by name, so an item that comes or goes never hands its DOM and state to its neighbour. */
export default function keyedItems(items: ItemList<Mithril.Children>): Mithril.Children {
  return Object.values(items.toObject())
    .sort((a, b) => b.priority - a.priority)
    .map(({ itemName, content }) => m.fragment({ key: itemName }, [content as Mithril.Children]));
}
