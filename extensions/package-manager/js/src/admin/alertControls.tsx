import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

/** Without keys: Alert lists its own dismiss button beside these, which has none, and Mithril throws on a mix. */
export default function alertControls(items: ItemList<Mithril.Children>): Mithril.Children[] {
  return items.toArray().map((control) => <>{control}</>);
}
