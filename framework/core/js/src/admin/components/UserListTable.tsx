import type Mithril from 'mithril';

import app from '../../admin/app';
import type User from '../../common/models/User';
import { renderColumn } from '../../common/resource/fieldValues';
import ItemList from '../../common/utils/ItemList';
import classList from '../../common/utils/classList';
import ResourceTable, { type ColumnData as ResourceColumnData, type ResourceTableAttrs } from './resource/ResourceTable';

import type { Field } from '../../common/resource/types';

type ColumnData = ResourceColumnData<User>;

/** Descriptor fields the page has its own columns for. */
const FIELD_COLUMNS = new Set(['username', 'displayName', 'joinTime', 'groups']);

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
  /**
   * The page's columns, plus the descriptor fields with a `ui.column` hint that the page doesn't show
   * itself. The page passes the result as `columns`, so that extensions of the table's `columns()` get
   * the whole list.
   */
  static mergeColumns(pageColumns: ItemList<ColumnData>, fields: ItemList<Field<User>> | null): ItemList<ColumnData> {
    const columns = new ItemList<ColumnData>();

    Object.entries(pageColumns.toObject()).forEach(([key, item]) => {
      const column = item.content as ColumnData;

      columns.add(
        key,
        { ...column, content: (user: User) => column.content(user) || app.translator.trans('core.admin.users.grid.invalid_column_content') },
        item.priority
      );
    });

    if (!fields) return columns;

    Object.entries(fields.toObject()).forEach(([key, item]) => {
      const field = item.content as Field<User>;

      if (!field.column || !field.descriptor?.ui?.column || FIELD_COLUMNS.has(key) || columns.has(key)) return;

      columns.add(
        key,
        { name: field.label, content: (user: User) => renderColumn(key, field, user), sort: field.column.sort, hidden: field.column.hidden },
        field.column.priority ?? item.priority
      );
    });

    return columns;
  }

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
