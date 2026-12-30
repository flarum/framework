import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type User from 'flarum/common/models/User';
import type ErasureRequest from '../../common/models/ErasureRequest';
export interface IErasureRequestSettingsAttrs extends ComponentAttrs {
    user: User;
}
export default class ErasureRequestSettings<CustomAttrs extends IErasureRequestSettingsAttrs = IErasureRequestSettingsAttrs> extends Component<CustomAttrs> {
    view(): JSX.Element;
    openRequest(): ErasureRequest | null;
    items(request: ErasureRequest | null): ItemList<Mithril.Children>;
    helpText(request: ErasureRequest | null): Mithril.Children;
    button(request: ErasureRequest | null): Mithril.Children;
}
