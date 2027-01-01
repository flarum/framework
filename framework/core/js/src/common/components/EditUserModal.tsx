import app from '../../common/app';
import FormModal, { IFormModalAttrs } from '../../common/components/FormModal';
import Button from './Button';
import GroupBadge from './GroupBadge';
import LoadingIndicator from './LoadingIndicator';
import Group from '../models/Group';
import sortGroups from '../utils/sortGroups';
import extractText from '../utils/extractText';
import ItemList from '../utils/ItemList';
import Stream from '../utils/Stream';
import type Mithril from 'mithril';
import type User from '../models/User';
import type { SaveAttributes, SaveRelationships } from '../Model';
import Form from './Form';

export interface IEditUserModalAttrs extends IFormModalAttrs {
  user: User;
}

export default class EditUserModal<CustomAttrs extends IEditUserModalAttrs = IEditUserModalAttrs> extends FormModal<CustomAttrs> {
  protected username!: Stream<string>;
  protected email!: Stream<string>;
  protected isEmailConfirmed!: Stream<boolean>;
  protected setPassword!: Stream<boolean>;
  protected clearEmailBounce!: Stream<boolean>;
  protected password!: Stream<string>;
  protected groups: Record<string, Stream<boolean>> = {};
  protected availableGroups: Group[] = [];
  protected groupsKnown: boolean = false;
  protected loadingUser: boolean = false;
  protected shown: boolean = false;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.setFields();

    if (!this.attrs.user.groups()) this.loadUser();
  }

  // Called again once a user who came without their groups has loaded.
  protected setFields(): void {
    const user = this.attrs.user;

    this.username = Stream(user.username() || '');
    this.email = Stream(user.email() || '');
    this.isEmailConfirmed = Stream(user.isEmailConfirmed() || false);
    this.setPassword = Stream(false as boolean);
    this.clearEmailBounce = Stream(false as boolean);
    this.password = Stream(user.password() || '');

    const groups = user.groups();
    const userGroups = groups || [];
    this.groupsKnown = !!groups;

    this.availableGroups = sortGroups(app.store.all<Group>('groups').filter((group) => ![Group.GUEST_ID, Group.MEMBER_ID].includes(group.id()!)));

    this.availableGroups.forEach((group) => {
      this.groups[group.id()!] = Stream(userGroups.includes(group));
    });
  }

  // A user can be in the store without their groups, which could then not be shown or edited.
  protected loadUser(): Promise<void> {
    this.loadingUser = true;

    return app.store.find<User>('users', this.attrs.user.id()!).then(
      () => {
        this.setFields();
        this.loadingUser = false;
        m.redraw.sync();
        // Focusing a field while the dialog is still sliding in scrolls it out of place.
        if (this.shown && !this.isDismissed()) this.onready();
      },
      () => this.hide()
    );
  }

  onready(): void {
    this.shown = true;
    super.onready();
  }

  className() {
    return 'EditUserModal Modal--small';
  }

  title() {
    return app.translator.trans('core.lib.edit_user.title');
  }

  content() {
    if (this.loadingUser) {
      return (
        <div className="Modal-body">
          <LoadingIndicator />
        </div>
      );
    }

    const fields = this.fields().toArray();
    return (
      <div className="Modal-body">
        {fields.length > 1 ? <Form>{this.fields().toArray()}</Form> : app.translator.trans('core.lib.edit_user.nothing_available')}
      </div>
    );
  }

  fields() {
    const items = new ItemList();

    if (this.attrs.user.canEditCredentials()) {
      items.add(
        'username',
        <div className="Form-group">
          <label>{app.translator.trans('core.lib.edit_user.username_heading')}</label>
          <input
            className="FormControl"
            name="username"
            placeholder={extractText(app.translator.trans('core.lib.edit_user.username_label'))}
            bidi={this.username}
            disabled={this.nonAdminEditingAdmin()}
          />
        </div>,
        40
      );

      if (app.session.user !== this.attrs.user) {
        items.add(
          'email',
          <div className="Form-group">
            <label>{app.translator.trans('core.lib.edit_user.email_heading')}</label>
            <input
              className="FormControl"
              name="email"
              placeholder={extractText(app.translator.trans('core.lib.edit_user.email_label'))}
              bidi={this.email}
              disabled={this.nonAdminEditingAdmin()}
            />
            {!this.isEmailConfirmed() && this.userIsAdmin(app.session.user) && (
              <Button className="Button Button--block" loading={this.loading} onclick={this.activate.bind(this)}>
                {app.translator.trans('core.lib.edit_user.activate_button')}
              </Button>
            )}
          </div>,
          30
        );

        items.add(
          'password',
          <div className="Form-group">
            <label>{app.translator.trans('core.lib.edit_user.password_heading')}</label>
            <div>
              <label className="checkbox">
                <input
                  type="checkbox"
                  onchange={(e: KeyboardEvent) => {
                    const target = e.target as HTMLInputElement;
                    this.setPassword(target.checked);
                    m.redraw.sync();
                    if (target.checked) this.$('[name=password]').select();
                    e.redraw = false;
                  }}
                  disabled={this.nonAdminEditingAdmin()}
                />
                {app.translator.trans('core.lib.edit_user.set_password_label')}
              </label>
            </div>
            {this.setPassword() && (
              <input
                className="FormControl"
                type="password"
                name="password"
                placeholder={extractText(app.translator.trans('core.lib.edit_user.password_label'))}
                bidi={this.password}
                disabled={this.nonAdminEditingAdmin()}
              />
            )}
          </div>,
          20
        );
      }
    }

    if (this.userIsAdmin(app.session.user) && this.attrs.user.emailBouncedAt()) {
      items.add(
        'clearEmailBounce',
        <div className="Form-group">
          <label className="checkbox">
            <input type="checkbox" name="clearEmailBounce" bidi={this.clearEmailBounce} />
            {app.translator.trans('core.lib.edit_user.clear_email_bounce_label')}
          </label>
        </div>,
        15
      );
    }

    if (this.canEditGroups()) {
      items.add(
        'groups',
        <div className="Form-group EditUserModal-groups">
          <label>{app.translator.trans('core.lib.edit_user.groups_heading')}</label>
          <div>
            {this.availableGroups.map((group) => (
              <label className="checkbox">
                <input
                  type="checkbox"
                  bidi={this.groups[group.id()!]}
                  disabled={group.id() === Group.ADMINISTRATOR_ID && (this.attrs.user === app.session.user || !this.userIsAdmin(app.session.user))}
                />
                <GroupBadge group={group} label={null} /> {group.nameSingular()}
              </label>
            ))}
          </div>
        </div>,
        10
      );
    }

    items.add(
      'submit',
      <div className="Form-group Form-controls">
        <Button className="Button Button--primary" type="submit" loading={this.loading}>
          {app.translator.trans('core.lib.edit_user.submit_button')}
        </Button>
      </div>,
      -10
    );

    return items;
  }

  activate() {
    this.loading = true;
    const data: SaveAttributes = {
      isEmailConfirmed: true,
    };

    if (this.username() !== this.attrs.user.username()) {
      data.username = this.username();
    }

    this.attrs.user
      .save(data, { errorHandler: this.onerror.bind(this) })
      .then(() => {
        this.isEmailConfirmed(true);
        this.loading = false;
        m.redraw();
      })
      .catch(() => {
        this.loading = false;
        m.redraw();
      });
  }

  data() {
    const data: SaveAttributes = {};
    const relationships: SaveRelationships = {};

    if (this.attrs.user.canEditCredentials() && !this.nonAdminEditingAdmin()) {
      // Only when changed: a username kept from Flarum 1.x can fail today's
      // rules, which would stop the rest of the user being saved.
      if (this.username() !== this.attrs.user.username()) {
        data.username = this.username();
      }

      if (app.session.user !== this.attrs.user) {
        data.email = this.email();
      }

      if (this.setPassword()) {
        data.password = this.password();
      }
    }

    if (this.canEditGroups()) {
      relationships.groups = Object.keys(this.groups)
        .filter((id) => this.groups[id]())
        .map((id) => app.store.getById<Group>('groups', id))
        .filter((g): g is Group => g instanceof Group);
    }

    if (this.userIsAdmin(app.session.user) && this.attrs.user.emailBouncedAt() && this.clearEmailBounce()) {
      data.emailBouncedAt = null;
    }

    data.relationships = relationships;

    return data;
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    this.loading = true;

    this.attrs.user
      .save(this.data(), { errorHandler: this.onerror.bind(this) })
      .then(this.hide.bind(this))
      .catch(() => {
        this.loading = false;
        m.redraw();
      });
  }

  protected canEditGroups(): boolean {
    return !!this.attrs.user.canEditGroups() && this.groupsKnown;
  }

  nonAdminEditingAdmin(): boolean {
    return this.userIsAdmin(this.attrs.user) && !this.userIsAdmin(app.session.user);
  }

  /**
   * @internal
   */
  protected userIsAdmin(user: User | null): boolean {
    return !!(user?.groups() || []).some((g) => g?.id() === Group.ADMINISTRATOR_ID);
  }
}
