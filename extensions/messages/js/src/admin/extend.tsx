import Extend from 'flarum/common/extenders';
import commonExtend from '../common/extend';
import app from 'flarum/admin/app';
import SettingDropdown from 'flarum/admin/components/SettingDropdown';
import type ExtensionPage from 'flarum/admin/components/ExtensionPage';
import RecipientGroupSettings from './components/RecipientGroupSettings';

export default [
  ...commonExtend,

  new Extend.Admin()
    .section(
      () => ({
        id: 'groups',
        icon: 'fas fa-users',
        label: app.translator.trans('flarum-messages.admin.sections.groups.label'),
        description: app.translator.trans('flarum-messages.admin.sections.groups.description'),
      }),
      10
    )
    .customSetting(
      function (this: ExtensionPage) {
        const selected = this.setting('flarum-messages.recipient_groups', '[]');
        return <RecipientGroupSettings value={selected()} onchange={selected} />;
      },
      0,
      'groups'
    )
    .permission(
      () => ({
        icon: 'fas fa-users',
        label: app.translator.trans('flarum-messages.admin.permissions.message_groups_label'),
        permission: 'dialog.messageGroups',
        allowGuest: false,
      }),
      'start',
      94
    )
    // Its default is registered in extend.php, where the server clamps it to 1–50 too.
    .setting(() => ({
      setting: 'flarum-messages.max_recipients',
      section: 'groups',
      type: 'number',
      min: 1,
      max: 50,
      label: app.translator.trans('flarum-messages.admin.settings.max_recipients_label'),
      help: app.translator.trans('flarum-messages.admin.settings.max_recipients_help'),
    }))
    // Off by default; registered in extend.php.
    .setting(() => ({
      setting: 'flarum-messages.allow_group_names',
      section: 'groups',
      type: 'boolean',
      label: app.translator.trans('flarum-messages.admin.settings.allow_group_names_label'),
      help: app.translator.trans('flarum-messages.admin.settings.allow_group_names_help'),
    }))
    .permission(
      () => ({
        icon: 'fas fa-envelope-open-text',
        label: app.translator.trans('flarum-messages.admin.permissions.send_messages_label'),
        permission: 'dialog.sendMessage',
        allowGuest: false,
      }),
      'start',
      95
    )
    .permission(
      () => ({
        icon: 'fas fa-pencil-alt',
        label: app.translator.trans('flarum-messages.admin.permissions.edit_own_messages_label'),
        id: 'flarum-messages.allow_edit_own_messages',
        setting: () => (
          <SettingDropdown
            default={'reply'}
            key="flarum-messages.allow_edit_own_messages"
            options={[
              { value: '-1', label: app.translator.trans('core.admin.permissions_controls.allow_indefinitely_button') },
              { value: '10', label: app.translator.trans('core.admin.permissions_controls.allow_ten_minutes_button') },
              { value: 'reply', label: app.translator.trans('core.admin.permissions_controls.allow_until_reply_button') },
              { value: '0', label: app.translator.trans('core.admin.permissions_controls.allow_never_button') },
            ]}
          />
        ),
      }),
      'reply',
      81
    )
    .permission(
      () => ({
        icon: 'far fa-trash-alt',
        label: app.translator.trans('flarum-messages.admin.permissions.delete_own_messages_label'),
        id: 'flarum-messages.allow_delete_own_messages',
        setting: () => {
          const minutes = parseInt(app.data.settings['flarum-messages.allow_delete_own_messages'], 10);

          return (
            <SettingDropdown
              default={'reply'}
              key="flarum-messages.allow_delete_own_messages"
              options={[
                { value: '-1', label: app.translator.trans('core.admin.permissions_controls.allow_indefinitely_button') },
                { value: '10', label: app.translator.trans('core.admin.permissions_controls.allow_ten_minutes_button') },
                { value: 'reply', label: app.translator.trans('core.admin.permissions_controls.allow_until_reply_button') },
                { value: '0', label: app.translator.trans('core.admin.permissions_controls.allow_never_button') },
              ]}
            />
          );
        },
      }),
      'reply',
      80
    )
    .permission(
      () => ({
        icon: 'fas fa-envelope-circle-check',
        label: app.translator.trans('flarum-messages.admin.permissions.message_users_without_permission_label'),
        permission: 'dialog.messageUsersWithoutPermission',
        allowGuest: false,
      }),
      'moderate',
      96
    )
    .permission(
      () => ({
        icon: 'fas fa-user-minus',
        label: app.translator.trans('flarum-messages.admin.permissions.remove_members_label'),
        permission: 'dialog.removeMembers',
        allowGuest: false,
      }),
      'moderate',
      96
    )
    .permission(
      () => ({
        icon: 'fas fa-times',
        label: app.translator.trans('flarum-messages.admin.permissions.delete_messages_forever_label'),
        permission: 'dialog.deleteMessages',
        allowGuest: false,
      }),
      'moderate',
      95
    )
    .permission(
      () => ({
        icon: 'fas fa-bolt',
        label: app.translator.trans('flarum-messages.admin.permissions.send_without_throttle_label'),
        permission: 'dialog.sendMessageWithoutThrottle',
        allowGuest: false,
      }),
      'moderate',
      95
    )
    .permission(
      () => ({
        icon: 'fas fa-bullseye',
        label: app.translator.trans('flarum-messages.admin.permissions.view_ips_label'),
        permission: 'dialog.viewIps',
        allowGuest: false,
      }),
      'moderate',
      94
    ),

  // flarum/flags is an optional dependency, so it has loaded before this runs.
  ...('flarum-flags' in flarum.extensions
    ? [
        new Extend.Admin()
          .permission(
            () => ({
              icon: 'fas fa-flag',
              label: app.translator.trans('flarum-messages.admin.permissions.flag_messages_label'),
              permission: 'dialog.flagMessages',
              allowGuest: false,
            }),
            'reply',
            79
          )
          // Admins only until a group is given it: reports hold private messages.
          .permission(
            () => ({
              icon: 'fas fa-flag',
              label: app.translator.trans('flarum-messages.admin.permissions.view_message_flags_label'),
              permission: 'dialog.viewFlags',
              allowGuest: false,
            }),
            'moderate',
            93
          ),
      ]
    : []),
];
