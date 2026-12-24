import app from 'flarum/admin/app';
import { extend, override } from 'flarum/common/extend';
import UsersDefinition from 'flarum/admin/resource/definitions/UsersDefinition';
import defaultErasureMode from './utils/defaultErasureMode';

import type ResourceDeleteModal from 'flarum/admin/components/resource/ResourceDeleteModal';

const DELETE_MODAL = 'flarum/admin/components/resource/ResourceDeleteModal';

function anonymizes(modal: ResourceDeleteModal): boolean {
  return modal.attrs.definition.type === 'users' && defaultErasureMode() === 'anonymization';
}

/** Deleting a user runs an erasure in the default mode, so the dialogs say what that does. */
export default function extendUserDeletion() {
  extend(UsersDefinition.prototype, 'resourceActions', function (items) {
    if (!items.has('delete')) return;

    const action = items.get('delete');
    const irreversible = app.translator.trans('core.lib.resource.bulk.delete_confirmation');

    switch (defaultErasureMode()) {
      case 'anonymization':
        items.setContent('delete', {
          ...action,
          confirmTitle: (count) => app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymization_confirmation_title', { count }),
        });
        break;
      case 'deletion':
        items.setContent('delete', {
          ...action,
          confirm: [app.translator.trans('flarum-gdpr.admin.userlist.delete.deletion_confirmation'), ' ', irreversible],
        });
        break;
      case null:
        items.setContent('delete', { ...action, confirm: irreversible });
    }
  });

  override<ResourceDeleteModal, 'title'>(DELETE_MODAL, 'title', function (original) {
    if (!anonymizes(this)) return original();

    return app.translator.trans('flarum-gdpr.admin.userlist.delete.anonymization_confirmation_title', { count: 1 });
  });

  extend<ResourceDeleteModal, 'bodyItems'>(DELETE_MODAL, 'bodyItems', function (items) {
    if (!anonymizes(this)) return;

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
