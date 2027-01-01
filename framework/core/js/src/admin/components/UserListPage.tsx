import Mithril from 'mithril';
import dayjs from 'dayjs';

import app from '../../admin/app';

import LoadingIndicator from '../../common/components/LoadingIndicator';
import Button from '../../common/components/Button';
import Dropdown from '../../common/components/Dropdown';

import humanTime from '../../common/helpers/humanTime';
import listItems from '../../common/helpers/listItems';

import type User from '../../common/models/User';
import type { IPageAttrs } from '../../common/components/Page';

import ItemList from '../../common/utils/ItemList';
import classList from '../../common/utils/classList';
import extractText from '../../common/utils/extractText';
import AdminPage from './AdminPage';
import { debounce } from '../../common/utils/throttleDebounce';
import CreateUserModal from './CreateUserModal';
import Icon from '../../common/components/Icon';
import Input from '../../common/components/Input';
import GambitsAutocompleteDropdown from '../../common/components/GambitsAutocompleteDropdown';
import Pagination from '../../common/components/Pagination';
import { GambitType } from '../../common/query/IGambit';
import type IGambit from '../../common/query/IGambit';

type ColumnData = {
  /**
   * Column title
   */
  name: Mithril.Children;
  /**
   * Component(s) to show for this column.
   */
  content: (user: User) => Mithril.Children;
  /**
   * Name of the users API sort for this column. Without one, the column can't be sorted.
   */
  sort?: string;
};

/**
 * Admin page which displays a paginated list of all users on the forum.
 */
export default class UserListPage extends AdminPage {
  private query: string = '';
  private throttledSearch = debounce(250, () => this.loadPage(0));

  /**
   * The current sort, prefixed with `-` when descending. Empty for the default order.
   */
  protected sort: string = '';

  /**
   * Incremented by each request, so that the response to an earlier one is discarded.
   */
  private generation: number = 0;

  /**
   * Number of users to load per page.
   */
  private numPerPage: number = 50;

  /**
   * Current page number. Zero-indexed.
   */
  private pageNumber: number = 0;

  /**
   * Page number being loaded. Zero-indexed.
   */
  private loadingPageNumber: number = 0;

  /**
   * Total number of forum users.
   *
   * Fetched from the active `AdminApplication` (`app`), with
   * data provided by `AdminPayload.php`, or `flarum/statistics`
   * if installed.
   */
  private userCount: number = app.data.modelStatistics.users.total;

  /**
   * Get total number of user pages.
   */
  private getTotalPageCount(): number {
    return Math.max(1, Math.ceil(Math.max(0, this.userCount) / this.numPerPage));
  }

  /**
   * This page's array of users.
   *
   * `undefined` when page loads as no data has been fetched.
   */
  private pageData: User[] | undefined = undefined;

  private isLoadingPage: boolean = false;

  oninit(vnode: Mithril.Vnode<IPageAttrs, this>) {
    super.oninit(vnode);

    // Other pages link to a filtered list with `?q=`.
    this.query = m.route.param('q') || '';

    const sort = m.route.param('sort') || '';

    // The API's error for an unknown sort repeats it, so never send one from a link.
    if (
      this.columns()
        .toArray()
        .some((column) => column.sort && column.sort === sort.replace(/^-/, ''))
    ) {
      this.sort = sort;
    }

    // Get page query value from URL
    const page = parseInt(m.route.param('page'));

    if (isNaN(page) || page < 1) {
      this.setUrlParams(1);
      this.pageNumber = 0;
    } else {
      this.pageNumber = page - 1;
    }

    this.loadingPageNumber = this.pageNumber;
  }

  /**
   * Component to render.
   */
  content() {
    if (typeof this.pageData === 'undefined') {
      this.loadPage(this.pageNumber);

      return [
        <section className="UserListPage-grid UserListPage-grid--loading">
          <LoadingIndicator containerClassName="LoadingIndicator--block" size="large" />
        </section>,
      ];
    }

    const columns = this.columns().toArray();

    return [
      <div className="UserListPage-header">{this.headerItems().toArray()}</div>,
      <section
        className={classList(['UserListPage-grid', this.isLoadingPage ? 'UserListPage-grid--loadingPage' : 'UserListPage-grid--loaded'])}
        style={{ '--columns': columns.length }}
        role="table"
        // +1 to account for header
        aria-rowcount={this.pageData.length + 1}
        aria-colcount={columns.length}
        aria-live="polite"
        aria-busy={this.isLoadingPage ? 'true' : 'false'}
      >
        {/* Render columns */}
        {columns.map((column, colIndex) => this.columnHeader(column, colIndex))}

        {/* Render user data */}
        {this.pageData.map((user, rowIndex) =>
          columns.map((col, colIndex) => {
            const columnContent = col.content && col.content(user);

            return (
              <div
                className={classList(['UserListPage-grid-rowItem', rowIndex % 2 > 0 && 'UserListPage-grid-rowItem--shaded'])}
                data-user-id={user.id()}
                data-column-name={col.itemName}
                aria-colindex={colIndex + 1}
                // +2 to account for 0-based index, and for the header row
                aria-rowindex={rowIndex + 2}
                role="cell"
              >
                {columnContent || app.translator.trans('core.admin.users.grid.invalid_column_content')}
              </div>
            );
          })
        )}

        {/* Loading spinner that shows when a new page is being loaded */}
        {this.isLoadingPage && <LoadingIndicator size="large" />}
      </section>,
      <Pagination
        currentPage={this.pageNumber + 1}
        loadingPageNumber={this.loadingPageNumber + 1}
        total={this.userCount}
        perPage={this.numPerPage}
        onChange={this.goToPage.bind(this)}
      />,
    ];
  }

  columnHeader(column: ColumnData, colIndex: number): Mithril.Children {
    const attrs = { className: 'UserListPage-grid-header', role: 'columnheader', 'aria-colindex': colIndex + 1, 'aria-rowindex': 1 };
    const { name, sort } = column;

    if (!sort) return <div {...attrs}>{name}</div>;

    const direction = this.sort === sort ? 'ascending' : this.sort === `-${sort}` ? 'descending' : 'none';
    const icon = { ascending: 'fas fa-arrow-up', descending: 'fas fa-arrow-down', none: 'fas fa-arrows-alt-v' }[direction];

    return (
      <div {...attrs} aria-sort={direction}>
        <Button className="Button Button--text UserListPage-sort" onclick={() => this.toggleSort(sort)}>
          {name}
          <Icon name={icon} className="UserListPage-sortIcon" />
        </Button>
      </div>
    );
  }

  toggleSort(sort: string) {
    this.sort = this.sort === sort ? `-${sort}` : this.sort === `-${sort}` ? '' : sort;
    this.goToPage(1);
  }

  headerItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    const onchange = (value: string) => {
      this.isLoadingPage = true;
      this.query = value;
      this.throttledSearch();
    };

    items.add(
      'search',
      <GambitsAutocompleteDropdown resource="users" query={this.query} onchange={onchange}>
        <Input
          type="search"
          placeholder={app.translator.trans('core.admin.users.search_placeholder')}
          clearable={true}
          loading={this.isLoadingPage}
          value={this.query}
          onchange={onchange}
        />
      </GambitsAutocompleteDropdown>,
      100
    );

    items.add(
      'totalUsers',
      <p class="UserListPage-totalUsers">{app.translator.trans('core.admin.users.total_users', { count: this.userCount })}</p>,
      90
    );

    items.add('actions', <div className="UserListPage-actions">{this.actionItems().toArray()}</div>, 80);

    items.add('filters', this.filters(), 70);

    return items;
  }

  /**
   * Every enabled user filter, as chips that add it to the search.
   */
  filters(): Mithril.Children {
    const gambits = app.search.gambits.for('users').filter((gambit) => gambit.enabled());

    if (!gambits.length) return null;

    return (
      <div className="UserListPage-filters">
        <span className="UserListPage-filters-label">{app.translator.trans('core.admin.users.filters_label')}</span>
        {gambits.flatMap((gambit) => {
          if (gambit.type === GambitType.Grouped) {
            const { group, key } = (gambit as IGambit<GambitType.Grouped>).suggestion();

            return (key instanceof Array ? key : [key]).map((value) => this.filterChip(group + ':' + value));
          }

          const { key, hint } = (gambit as IGambit<GambitType.KeyValue>).suggestion();

          return this.filterChip(key + ':', hint);
        })}
      </div>
    );
  }

  filterChip(filter: string, hint?: string): Mithril.Children {
    return (
      <Button className="Button UserListPage-filter" onclick={() => this.addFilter(filter)}>
        <code>{filter}</code>
        {!!hint && <span className="UserListPage-filter-hint">{hint}</span>}
      </Button>
    );
  }

  /**
   * Add a filter to the search. A complete one (`is:suspended`) searches at
   * once; a key (`group:`) waits in the input for its value.
   */
  addFilter(filter: string) {
    this.query = this.query.trim() ? this.query.trim() + ' ' + filter : filter;

    if (filter.endsWith(':')) {
      const input = this.element?.querySelector<HTMLInputElement>('.UserListPage-header input[type=search]');

      input?.focus();
      input?.setSelectionRange(this.query.length, this.query.length);
    } else {
      this.isLoadingPage = true;
      this.throttledSearch();
    }
  }

  actionItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'createUser',
      <Button
        className="Button UserListPage-createUserBtn"
        icon="fas fa-user-plus"
        onclick={() =>
          app.modal.show(CreateUserModal, {
            onCreated: (user: User) => {
              this.userCount++;
              if (app.data?.modelStatistics?.users) {
                app.data.modelStatistics.users.total = this.userCount;
              }
              this.isLoadingPage = true;
              this.loadPage(this.pageNumber);
            },
          })
        }
      >
        {app.translator.trans('core.admin.users.create_user_button')}
      </Button>,
      100
    );

    return items;
  }

  /**
   * Build an item list of columns to show for each user.
   *
   * Each column in the list should be an object with keys `name` and `content`.
   *
   * `name` is a string that will be used as the column name.
   * `content` is a function with the User model passed as the first and only argument.
   *
   * See `UserListPage.tsx` for examples.
   */
  columns(): ItemList<ColumnData> {
    const columns = new ItemList<ColumnData>();

    columns.add(
      'id',
      {
        name: app.translator.trans('core.admin.users.grid.columns.user_id.title'),
        content: (user: User) => user.id() ?? null,
      },
      100
    );

    columns.add(
      'username',
      {
        name: app.translator.trans('core.admin.users.grid.columns.username.title'),
        sort: 'username',
        content: (user: User) => {
          const profileUrl = `${app.forum.attribute('baseUrl')}/u/${user.slug()}`;

          return (
            <a
              target="_blank"
              href={profileUrl}
              title={extractText(app.translator.trans('core.admin.users.grid.columns.username.profile_link_tooltip', { username: user.username() }))}
            >
              {user.username()}
            </a>
          );
        },
      },
      90
    );

    columns.add(
      'displayName',
      {
        name: app.translator.trans('core.admin.users.grid.columns.display_name.title'),
        content: (user: User) => user.displayName(),
      },
      85
    );

    columns.add(
      'joinDate',
      {
        name: app.translator.trans('core.admin.users.grid.columns.join_time.title'),
        sort: 'joinedAt',
        content: (user: User) => (
          <span className="UserList-joinDate" title={user.joinTime()}>
            {app.translator.formatDateTime(dayjs(user.joinTime()), 'core.lib.datetime_formats.userListJoinDate')}
          </span>
        ),
      },
      80
    );

    columns.add(
      'lastSeen',
      {
        name: app.translator.trans('core.admin.users.grid.columns.last_seen.title'),
        sort: 'lastSeenAt',
        content: (user: User) => {
          const lastSeenAt = user.lastSeenAt();

          return lastSeenAt ? humanTime(lastSeenAt) : app.translator.trans('core.admin.users.grid.columns.last_seen.never');
        },
      },
      75
    );

    columns.add(
      'groupBadges',
      {
        name: app.translator.trans('core.admin.users.grid.columns.group_badges.title'),
        content: (user: User) => {
          const badges = user.badges().toArray();

          if (badges.length) {
            return <ul className="DiscussionHero-badges badges">{listItems(badges)}</ul>;
          } else {
            return app.translator.trans('core.admin.users.grid.columns.group_badges.no_badges');
          }
        },
      },
      70
    );

    columns.add(
      'emailAddress',
      {
        name: app.translator.trans('core.admin.users.grid.columns.email.title'),
        content: (user: User) => {
          function setEmailVisibility(visible: boolean) {
            // Get needed jQuery element refs
            const emailContainer = $(`[data-column-name=emailAddress][data-user-id=${user.id()}] .UserList-email`);
            const emailAddress = emailContainer.find('.UserList-emailAddress');
            const emailToggleButton = emailContainer.find('.UserList-emailIconBtn');
            const emailToggleButtonIcon = emailToggleButton.find('.icon');

            emailToggleButton.attr(
              'title',
              extractText(
                visible
                  ? app.translator.trans('core.admin.users.grid.columns.email.visibility_hide')
                  : app.translator.trans('core.admin.users.grid.columns.email.visibility_show')
              )
            );

            emailAddress.attr('aria-hidden', visible ? null : 'true');

            if (visible) {
              emailToggleButtonIcon.addClass('fa-eye');
              emailToggleButtonIcon.removeClass('fa-eye-slash');
            } else {
              emailToggleButtonIcon.removeClass('fa-eye');
              emailToggleButtonIcon.addClass('fa-eye-slash');
            }

            // Need the string interpolation to prevent TS error.
            emailContainer.attr('data-email-shown', `${visible}`);
          }

          function toggleEmailVisibility() {
            const emailContainer = $(`[data-column-name=emailAddress][data-user-id=${user.id()}] .UserList-email`);
            const emailShown = emailContainer.attr('data-email-shown') === 'true';

            if (emailShown) {
              setEmailVisibility(false);
            } else {
              setEmailVisibility(true);
            }
          }

          return (
            <div className="UserList-email" key={user.id()} data-email-shown="false">
              <span className="UserList-emailAddress" aria-hidden="true" onclick={() => setEmailVisibility(true)}>
                {user.email()}
              </span>
              <button
                onclick={toggleEmailVisibility}
                className="Button Button--text UserList-emailIconBtn"
                type="button"
                title={app.translator.trans('core.admin.users.grid.columns.email.visibility_show')}
              >
                <Icon name="far fa-eye-slash fa-fw" className="icon" />
              </button>
            </div>
          );
        },
      },
      70
    );

    // Only meaningful when the active mail driver can actually report bounces.
    // With drivers that can't (e.g. SMTP/Sendmail), every user would read the
    // same and imply monitoring that isn't happening — so we omit the column.
    if (app.forum.attribute('mailDriverSupportsBounceReporting')) {
      columns.add(
        'emailBounced',
        {
          name: app.translator.trans('core.admin.users.grid.columns.email_bounced.title'),
          content: (user: User) => {
            const bouncedAt = user.emailBouncedAt();

            if (!bouncedAt) {
              // Absence of a reported bounce — NOT a positive "delivered"
              // signal, so we render a neutral dash rather than "OK".
              return <span className="UserList-emailDelivery-ok">—</span>;
            }

            return (
              <span className="UserList-emailDelivery-bounced" title={dayjs(bouncedAt).format('LLL')}>
                {user.emailBounceReason() || app.translator.trans('core.admin.users.grid.columns.email_bounced.bounced')}
                {' — '}
                {dayjs(bouncedAt).fromNow()}
              </span>
            );
          },
        },
        65
      );
    }

    columns.add(
      'userActions',
      {
        name: app.translator.trans('core.admin.users.grid.columns.user_actions.title'),
        content: (user: User) => (
          <Dropdown
            className="UserList-userActions"
            buttonClassName="Button UserList-userActionsBtn Button--icon Button--flat"
            menuClassName="Dropdown-menu--right"
            icon="fas fa-ellipsis-h"
          >
            {this.userActionItems(user).toArray()}
          </Dropdown>
        ),
      },
      -90
    );

    return columns;
  }

  userActionItems(user: User): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'editUser',
      <Button
        icon="fas fa-pencil-alt"
        title={app.translator.trans('core.admin.users.grid.columns.user_actions.edit_user.tooltip', { username: user.displayName() }, true)}
        onclick={() => app.modal.show(() => import('../../common/components/EditUserModal'), { user })}
      >
        {app.translator.trans('core.admin.users.grid.columns.user_actions.edit_user.button')}
      </Button>
    );

    return items;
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
   * Asynchronously fetch the next set of users to be rendered.
   *
   * Returns an array of Users, plus the raw API payload.
   *
   * Uses the `this.numPerPage` as the response limit, and automatically calculates the offset required from `pageNumber`.
   *
   * @param pageNumber The **zero-based** page number to load and display
   */
  async loadPage(pageNumber: number) {
    if (pageNumber < 0) pageNumber = 0;

    this.loadingPageNumber = pageNumber;
    this.setUrlParams(pageNumber + 1);

    const generation = ++this.generation;

    app.store
      .find<User[]>('users', {
        filter: { q: this.query },
        page: {
          limit: this.numPerPage,
          offset: pageNumber * this.numPerPage,
        },
        ...(this.sort && { sort: this.sort }),
      })
      .then((apiData) => {
        if (generation !== this.generation) return;

        let data = apiData;

        // @ts-ignore
        delete data.payload;

        const lastPage = this.getTotalPageCount();

        if (pageNumber > lastPage) {
          this.loadPage(lastPage - 1);
        } else {
          this.pageData = data;
          this.pageNumber = pageNumber;
          this.loadingPageNumber = pageNumber;
          this.isLoadingPage = false;
        }

        m.redraw();
      })
      .catch((err: Error) => {
        console.error(err);

        if (generation !== this.generation) return;

        this.pageData = [];
        this.pageNumber = pageNumber;
        this.isLoadingPage = false;
        m.redraw();
      });
  }

  /**
   * @param page The **1-based** page number
   */
  goToPage(page: number) {
    this.isLoadingPage = true;
    this.loadPage(page - 1);
  }

  private setUrlParams(pageNumber: number) {
    const search = window.location.hash.split('?', 2);
    const params = new URLSearchParams(search?.[1] ?? '');

    params.set('page', `${pageNumber}`);

    if (this.query) {
      params.set('q', this.query);
    } else {
      params.delete('q');
    }

    if (this.sort) {
      params.set('sort', this.sort);
    } else {
      params.delete('sort');
    }

    // window.location.hash = search?.[0] + '?' + params.toString();
    window.history.replaceState(null, '', search?.[0] + '?' + params.toString());
  }
}
