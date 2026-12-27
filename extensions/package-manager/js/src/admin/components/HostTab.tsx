import Component from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import keyedItems from '../keyedItems';
import HostPanel, { type HostPanelAttrs } from './HostPanel';
import TrashPanel from './TrashPanel';

export default class HostTab extends Component<HostPanelAttrs> {
  view() {
    return keyedItems(this.items());
  }

  items(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('host', <HostPanel host={this.attrs.host} onchange={this.attrs.onchange} />, 20);
    items.add('trash', <TrashPanel />, 10);

    return items;
  }
}
