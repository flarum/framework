import Component from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import { type HostPanelAttrs } from './HostPanel';
export default class HostTab extends Component<HostPanelAttrs> {
    view(): Mithril.Children;
    items(): ItemList<Mithril.Children>;
}
