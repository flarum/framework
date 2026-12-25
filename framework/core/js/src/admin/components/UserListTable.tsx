import type Mithril from 'mithril';

import type User from '../../common/models/User';
import type ItemList from '../../common/utils/ItemList';
import classList from '../../common/utils/classList';
import ResourceTable, { type ColumnData as ResourceColumnData, type ResourceTableAttrs } from './resource/ResourceTable';

type ColumnData = ResourceColumnData<User>;

export interface UserListTableAttrs extends ResourceTableAttrs<User> {
  createUser: () => void;
  editUser: (user: User) => void;
  actionItems: () => ItemList<Mithril.Children>;
  ontable?: (table: UserListTable) => void;
}

/**
 * The user list's table. For extensions, the container, header cells and body cells carry
 * `UserListPage-grid*` classes, the rows and body cells `data-user-id`.
 */
export default class UserListTable extends ResourceTable<User, UserListTableAttrs> {
  oninit(vnode: Mithril.Vnode<UserListTableAttrs, this>) {
    super.oninit(vnode);

    this.attrs.ontable?.(this);
  }

  actionItems(): ItemList<Mithril.Children> {
    const items = super.actionItems();

    items.remove('create');

    return items.merge(this.attrs.actionItems());
  }

  create(): void {
    this.attrs.createUser();
  }

  edit(user: User): void {
    this.attrs.editUser(user);
  }

  containerClassName(): string {
    let state = 'loaded';

    if (this.list.isLoading()) state = this.list.getPages().length ? 'loadingPage' : 'loading';

    return classList(super.containerClassName(), 'UserListPage-grid', `UserListPage-grid--${state}`);
  }

  headerView(key: string, column: ColumnData): Mithril.Children {
    return super.headerView(key, { ...column, className: classList(column.className, 'UserListPage-grid-header') });
  }

  rowView(user: User, columns: [string, ColumnData][], selectable: boolean = false): Mithril.Children {
    return super.rowView(
      user,
      columns.map(([key, column]) => [
        key,
        {
          ...column,
          className: classList(column.className, 'UserListPage-grid-rowItem'),
          attrs: (model: User) => ({ ...(column.attrs?.(model) ?? {}), 'data-user-id': model.id() }),
        },
      ]),
      selectable
    );
  }

  rowAttrs(user: User): Record<string, unknown> {
    return { ...super.rowAttrs(user), 'data-user-id': user.id() };
  }
}
