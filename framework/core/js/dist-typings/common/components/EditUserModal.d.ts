import FormModal, { IFormModalAttrs } from '../../common/components/FormModal';
import Group from '../models/Group';
import ItemList from '../utils/ItemList';
import Stream from '../utils/Stream';
import type Mithril from 'mithril';
import type User from '../models/User';
import type { SaveAttributes } from '../Model';
export interface IEditUserModalAttrs extends IFormModalAttrs {
    user: User;
}
export default class EditUserModal<CustomAttrs extends IEditUserModalAttrs = IEditUserModalAttrs> extends FormModal<CustomAttrs> {
    protected username: Stream<string>;
    protected email: Stream<string>;
    protected isEmailConfirmed: Stream<boolean>;
    protected setPassword: Stream<boolean>;
    protected clearEmailBounce: Stream<boolean>;
    protected password: Stream<string>;
    protected groups: Record<string, Stream<boolean>>;
    protected availableGroups: Group[];
    protected groupsKnown: boolean;
    protected loadingUser: boolean;
    protected shown: boolean;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    protected setFields(): void;
    protected loadUser(): Promise<void>;
    onready(): void;
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
    fields(): ItemList<unknown>;
    activate(): void;
    data(): SaveAttributes;
    onsubmit(e: SubmitEvent): void;
    protected canEditGroups(): boolean;
    nonAdminEditingAdmin(): boolean;
    /**
     * @internal
     */
    protected userIsAdmin(user: User | null): boolean;
}
