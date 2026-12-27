import app from 'flarum/admin/app';
import { extend } from 'flarum/common/extend';
import DashboardPage from 'flarum/admin/components/DashboardPage';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';
import isExtensionEnabled from 'flarum/admin/utils/isExtensionEnabled';
import type { Extension } from 'flarum/admin/AdminApplication';
import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import UpdateBanner from './components/UpdateBanner';
import { alertError } from './errors';

export { default as extend } from './extend';

app.initializers.add('flarum/extension-manager', () => {
  // Below core's warnings (85 and up), above the status widget (80).
  extend(DashboardPage.prototype, 'availableWidgets', function (items: ItemList<Mithril.Children>) {
    items.add('extension-manager-updates', <UpdateBanner />, 83);
  });

  /*
   * Beside core's Purge button, and like it only on a disabled extension:
   * taking the files from one still switched on leaves the forum unable to
   * load it.
   */
  extend(ExtensionPage.prototype, 'topItems', function (this: ExtensionPage, items: ItemList<Mithril.Children>) {
    const extension = this.extension;

    if (!extension || isExtensionEnabled(extension.id)) return;

    // It cannot remove itself while it is doing the removing.
    if (extension.id === 'flarum-extension-manager') return;

    items.add(
      'extension-manager-remove',
      <Button icon="fas fa-trash-alt" className="Button" onclick={() => confirmRemove(extension)}>
        {app.translator.trans('flarum-extension-manager.admin.extensions.remove_files')}
      </Button>,
      -10
    );
  });
});

function confirmRemove(extension: Extension) {
  const name = extension.extra?.['flarum-extension']?.title || extension.name;

  app
    .confirm({
      title: app.translator.trans('flarum-extension-manager.admin.extensions.remove_confirm_title', { name }),
      message: app.translator.trans('flarum-extension-manager.admin.extensions.remove_confirm', { name }),
      confirmText: app.translator.trans('flarum-extension-manager.admin.extensions.remove'),
      danger: true,
    })
    .then((confirmed) => confirmed && removeWithExtensionManager(extension));
}

/** Starts a removal, then opens the page that shows its progress. */
function removeWithExtensionManager(extension: Extension) {
  app
    .request({
      method: 'POST',
      url: app.forum.attribute('apiUrl') + '/extension-manager/update',
      body: { packages: [extension.name], mode: 'remove' },
      errorHandler: alertError('flarum-extension-manager.admin.run.start_failed'),
    })
    .then(() => m.route.set(app.route('extension', { id: 'flarum-extension-manager' })))
    .catch(() => {
      // Already shown by alertError.
    });
}
