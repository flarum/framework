import Mithril from 'mithril';

import app from '../../admin/app';

import type User from '../../common/models/User';
import type { IPageAttrs } from '../../common/components/Page';
import type ModalManagerState from '../../common/states/ModalManagerState';

import ItemList from '../../common/utils/ItemList';
import AdminPage from './AdminPage';
import CreateUserModal from './CreateUserModal';
import type ResourceDefinition from '../../common/resource/ResourceDefinition';
import type ResourceListState from '../../common/resource/ResourceListState';
import LoadingIndicator from '../../common/components/LoadingIndicator';
import type { ColumnData as ResourceColumnData } from './resource/ResourceTable';
import type UserListTable from './UserListTable';

export type ColumnData = ResourceColumnData<User>;

/** A modal class or a loader of one. */
export type UserListModal = Parameters<ModalManagerState['show']>[0];

const loadEditUserModal = () => import('../../common/components/EditUserModal');

/**
 * Admin page which displays a paginated list of all users on the forum.
 */
export default class UserListPage extends AdminPage {
  protected definition!: ResourceDefinition<User>;

  list!: ResourceListState<User>;

  table: UserListTable | null = null;

  protected Table: typeof UserListTable | null = null;

  shownEmails = new Set<string>();

  /**
   * This page's array of users.
   *
   * `undefined` until a page has been fetched.
   */
  protected get pageData(): User[] | undefined {
    return this.list.getPages().length ? this.list.getItems() : undefined;
  }

  /**
   * Number of users to load per page.
   */
  protected get numPerPage(): number {
    return this.list.pageSize ?? 50;
  }

  oninit(vnode: Mithril.Vnode<IPageAttrs, this>) {
    super.oninit(vnode);

    this.definition = app.resources.get<User>('users');

    import('./resource/tables').then(({ UserListTable, ResourceListState }) => {
      this.list = new ResourceListState<User>(this.definition, { pageSize: 50 });
      this.Table = UserListTable;
      m.redraw();
    });
  }

  /**
   * Component to render.
   */
  content() {
    const UserListTable = this.Table;

    if (!UserListTable) return <LoadingIndicator />;

    return [
      <UserListTable
        definition={this.definition}
        state={this.list}
        className="UserListPage-table"
        columns={UserListTable.mergeColumns(this.columns(), this.table?.fields ?? null)}
        page={this}
      />,
    ];
  }

  actionItems(): ItemList<Mithril.Children> {
    return this.loadedTable('actionItems').pageActionItems(this);
  }

  /** Shown with an `onCreated(user)` callback. */
  createModal(): UserListModal {
    return CreateUserModal;
  }

  /** Shown with `user` and an `onsaved(user)` callback. */
  editModal(_user: User): UserListModal {
    return loadEditUserModal;
  }

  /**
   * Build an item list of columns to show for each user.
   *
   * Each column in the list should be an object with keys `name` and `content`.
   *
   * `name` is a string that will be used as the column name.
   * `content` is a function with the User model passed as the first and only argument.
   *
   * Optional keys: see `ColumnData` in `resource/ResourceTable`.
   *
   * See `UserListTable.tsx` for examples.
   */
  columns(): ItemList<ColumnData> {
    return this.loadedTable('columns').pageColumns(this);
  }

  protected loadedTable(caller: string): typeof UserListTable {
    if (!this.Table) {
      throw new Error(`UserListPage: wait for the table to load before ${caller}().`);
    }

    return this.Table;
  }

  userActionItems(user: User): ItemList<Mithril.Children> {
    return this.table?.rowActionItems(user) ?? new ItemList<Mithril.Children>();
  }

  headerInfo() {
    return {
      className: 'UserListPage',
      icon: 'fas fa-users',
      title: app.translator.trans('core.admin.users.title'),
      description: app.translator.trans('core.admin.users.description'),
    };
  }

  /**
   * @param pageNumber The **zero-based** page number to load and display
   */
  async loadPage(pageNumber: number) {
    if (pageNumber < 0) pageNumber = 0;

    try {
      await this.list.goto(pageNumber + 1);
    } catch {
      // The request has already shown its error.
    } finally {
      m.redraw();
    }
  }

  /**
   * @param page The **1-based** page number
   */
  goToPage(page: number) {
    this.loadPage(page - 1);
  }
}
