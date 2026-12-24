import app from 'flarum/admin/app';
import { extend, override } from 'flarum/common/extend';
import UsersDefinition from 'flarum/admin/resource/definitions/UsersDefinition';
import defaultErasureMode from './utils/defaultErasureMode';

import type ResourceActionModal from 'flarum/admin/components/resource/ResourceActionModal';
import type ResourceDeleteModal from 'flarum/admin/components/resource/ResourceDeleteModal';

const DELETE_MODAL = 'flarum/admin/components/resource/ResourceDeleteModal';

function erasureMode(modal: ResourceDeleteModal) {
  return modal.attrs.definition.type === 'users' ? defaultErasureMode() : undefined;
}

/** Deleting a user runs an erasure in the default mode, so the dialogs say what that does. */
export default function extendUserDeletion() {
  extend(UsersDefinition.prototype, 'resourceActions', function (items) {
    if (!items.has('delete')) return;

    const action = items.get('delete');

    switch (defaultErasureMode()) {
      case 'anonymization':
        items.setContent('delete', {
          ...action,
          label: app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymize_button'),
          icon: 'fas fa-user-secret',
          confirmTitle: (count) => app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymization_confirmation_title', { count }),
          // Without it, the result speaks of processed entries, not of deleted ones.
          result: undefined,
        });
        break;
      case 'deletion':
        items.setContent('delete', {
          ...action,
          confirm: (count) => [
            app.translator.trans('flarum-gdpr.admin.userlist.delete.deletion_confirmation', { count }),
            ' ',
            app.translator.trans('core.lib.resource.bulk.delete_confirmation'),
          ],
        });
        break;
      case null:
        items.setContent('delete', {
          ...action,
          confirmTitle: app.translator.trans('flarum-gdpr.admin.userlist.delete.default_not_enabled_title'),
          confirm: (count) => app.translator.trans('flarum-gdpr.admin.userlist.delete.default_not_enabled', { count }),
        });
    }
  });

  override<ResourceDeleteModal, 'title'>(DELETE_MODAL, 'title', function (original) {
    switch (erasureMode(this)) {
      case 'anonymization':
        return app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymization_confirmation_title', { count: 1 });
      case null:
        return app.translator.trans('flarum-gdpr.admin.userlist.delete.default_not_enabled_title');
      default:
        return original();
    }
  });

  override<ResourceDeleteModal, 'submitLabel'>(DELETE_MODAL, 'submitLabel', function (original) {
    if (erasureMode(this) !== 'anonymization') return original();

    return app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymize_button');
  });

  extend<ResourceDeleteModal, 'footerItems'>(DELETE_MODAL, 'footerItems', function (items) {
    if (erasureMode(this) === null) items.remove('submit');
  });

  extend<ResourceActionModal, 'footerItems'>('flarum/admin/components/resource/ResourceActionModal', 'footerItems', function (items) {
    const { definition, action } = this.attrs;

    if (definition.type === 'users' && action.key === 'delete' && defaultErasureMode() === null) items.remove('submit');
  });

  extend<ResourceDeleteModal, 'bodyItems'>(DELETE_MODAL, 'bodyItems', function (items) {
    const mode = erasureMode(this);

    if (mode === null) items.remove('confirmation');
    if (mode !== 'anonymization') return;

    items.setContent(
      'confirmation',
      <p className="ResourceDeleteModal-confirmation">
        {app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymization_confirmation', {
          name: <strong>{this.attrs.definition.recordLabel(this.attrs.model)}</strong>,
        })}
      </p>
    );
  });
}
