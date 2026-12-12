import Modal, { type IInternalModalAttrs } from 'flarum/common/components/Modal';
import type Dialog from '../../common/models/Dialog';
import type User from 'flarum/common/models/User';
import Group from 'flarum/common/models/Group';
import ItemList from 'flarum/common/utils/ItemList';
import Mithril from 'mithril';
export interface IDetailsModalAttrs extends IInternalModalAttrs {
    dialog: Dialog;
    onchange?: () => void;
}
export default class DetailsModal<CustomAttrs extends IDetailsModalAttrs = IDetailsModalAttrs> extends Modal<CustomAttrs> {
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
    canRemove(recipient: User): boolean;
    removeButton(name: string, users: User[], groups: Group[]): Mithril.Children;
    remove(name: string, users: User[], groups: Group[]): Promise<void>;
    infoItems(): ItemList<Mithril.Children>;
}
