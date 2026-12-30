import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
/** Keyed by name, so an item that comes or goes never hands its DOM and state to its neighbour. */
export default function keyedItems(items: ItemList<Mithril.Children>): Mithril.Children;
