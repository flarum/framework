import type Mithril from 'mithril';
import dayjs from 'dayjs';

import app from '../../admin/app';
import Button from '../../common/components/Button';
import Icon from '../../common/components/Icon';
import listItems from '../../common/helpers/listItems';
import type User from '../../common/models/User';
import { renderColumn } from '../../common/resource/fieldValues';
import ItemList from '../../common/utils/ItemList';
import classList from '../../common/utils/classList';
import extractText from '../../common/utils/extractText';
import ResourceTable, { type ColumnData as ResourceColumnData, type ResourceTableAttrs } from './resource/ResourceTable';

import type { Field } from '../../common/resource/types';
import type UserListPage from './UserListPage';

type ColumnData = ResourceColumnData<User>;

/** Descriptor fields the page has its own columns for. */
const FIELD_COLUMNS = new Set(['username', 'displayName', 'joinTime', 'groups']);

export interface UserListTableAttrs extends ResourceTableAttrs<User> {
  page: UserListPage;
}

function showCreateModal(page: UserListPage): void {
  app.modal.show(page.createModal(), {
    onCreated: () => page.loadPage(page.list.currentPage() - 1),
  });
}

export default class UserListTable extends ResourceTable<User, UserListTableAttrs> {
  /** The bodies of the page's `columns()` and `actionItems()`: `extend()` those. */
  static pageColumns(page: UserListPage): ItemList<ColumnData> {
    const columns = new ItemList<ColumnData>();

    columns.add(
      'id',
      {
        name: app.translator.trans('core.admin.users.grid.columns.user_id.title'),
        content: (user: User) => user.id() ?? null,
        toggleable: false,
      },
      100
    );

    columns.add(
      'username',
      {
        name: app.translator.trans('core.admin.users.grid.columns.username.title'),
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
        sort: 'username',
        toggleable: false,
      },
      90
    );

    columns.add(
      'displayName',
      {
        name: app.translator.trans('core.admin.users.grid.columns.display_name.title'),
        content: (user: User) => user.displayName(),
        // The display names of flarum/nicknames can contain zero-width spaces.
        csv: (user: User) => user.displayName().replace(/\u200B/g, ''),
      },
      85
    );

    columns.add(
      'joinDate',
      {
        name: app.translator.trans('core.admin.users.grid.columns.join_time.title'),
        content: (user: User) => (
          <span className="UserList-joinDate" title={user.joinTime()}>
            {app.translator.formatDateTime(dayjs(user.joinTime()), 'core.lib.datetime_formats.userListJoinDate')}
          </span>
        ),
        sort: 'joinedAt',
        csv: (user: User) => user.joinTime()?.toISOString() ?? null,
      },
      80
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
        csv: (user: User) =>
          (user.groups() || [])
            .filter(Boolean)
            .map((group) => group!.nameSingular())
            .join('; '),
      },
      70
    );

    columns.add(
      'emailAddress',
      {
        name: app.translator.trans('core.admin.users.grid.columns.email.title'),
        content: (user: User) => {
          const shown = page.shownEmails.has(user.id()!);
          const setEmailVisibility = (visible: boolean) => {
            if (visible) page.shownEmails.add(user.id()!);
            else page.shownEmails.delete(user.id()!);
          };

          return (
            <div className="UserList-email" key={user.id()} data-email-shown={`${shown}`}>
              <span className="UserList-emailAddress" aria-hidden={shown ? undefined : 'true'} onclick={() => setEmailVisibility(true)}>
                {user.email()}
              </span>
              <button
                onclick={() => setEmailVisibility(!shown)}
                className="Button Button--text UserList-emailIconBtn"
                type="button"
                title={extractText(
                  app.translator.trans(
                    shown ? 'core.admin.users.grid.columns.email.visibility_hide' : 'core.admin.users.grid.columns.email.visibility_show'
                  )
                )}
              >
                <Icon name={shown ? 'far fa-eye fa-fw' : 'far fa-eye-slash fa-fw'} className="icon" />
              </button>
            </div>
          );
        },
        csv: (user: User) => user.email() ?? '',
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
        name: <span className="visually-hidden">{app.translator.trans('core.admin.users.grid.columns.user_actions.title')}</span>,
        content: (user: User) => page.table?.rowActionsMenu(user, page.userActionItems(user)) ?? null,
        className: 'ResourceTable-actions',
        toggleable: false,
      },
      -90
    );

    return columns;
  }

  static pageActionItems(page: UserListPage): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'createUser',
      <Button className="Button Button--primary UserListPage-createUserBtn" icon="fas fa-user-plus" onclick={() => showCreateModal(page)}>
        {app.translator.trans('core.admin.users.create_user_button')}
      </Button>,
      -100
    );

    return items;
  }

  /** The page's columns, plus the descriptor fields with a `ui.column` hint that the page doesn't show itself. */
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

    this.attrs.page.table = this;
  }

  actionItems(): ItemList<Mithril.Children> {
    const items = super.actionItems();

    items.remove('create');

    return items.merge(this.attrs.page.actionItems());
  }

  create(): void {
    showCreateModal(this.attrs.page);
  }

  edit(user: User): void {
    app.modal.show(this.attrs.page.editModal(user), {
      user,
      onsaved: () => m.redraw(),
    });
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
