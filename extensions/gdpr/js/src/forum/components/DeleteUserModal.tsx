import Form from 'flarum/common/components/Form';
import app from 'flarum/forum/app';
import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import User from 'flarum/common/models/User';
import type Mithril from 'mithril';
import username from 'flarum/common/helpers/username';
import Button from 'flarum/common/components/Button';

interface DeleteUserModalAttrs extends IInternalModalAttrs {
  user: User;
}

export default class DeleteUserModal extends Modal<DeleteUserModalAttrs> {
  user!: User;
  loadingAnonymization: boolean = false;
  loadingDeletion: boolean = false;

  oninit(vnode: Mithril.Vnode<DeleteUserModalAttrs, this>) {
    super.oninit(vnode);

    this.user = this.attrs.user;
  }

  className() {
    return 'DeleteUserModal Modal--small';
  }

  title() {
    return app.translator.trans('flarum-gdpr.forum.delete_user.title', {
      username: username(this.user),
    });
  }

  content() {
    const anonymizationAllowed = app.forum.attribute<boolean>('erasureAnonymizationAllowed');
    const deletionAllowed = app.forum.attribute<boolean>('erasureDeletionAllowed');
    const defaultMode = app.forum.attribute<string>('erasureDefaultMode');
    const defaultAllowed = (defaultMode === 'anonymization' && anonymizationAllowed) || (defaultMode === 'deletion' && deletionAllowed);
    // If the default is the only method enabled, its own button would do the same.
    const offerMethods = !defaultAllowed || (anonymizationAllowed && deletionAllowed);
    const busy = this.loading || this.loadingAnonymization || this.loadingDeletion;

    return (
      <div className="Modal-body">
        <Form className="Form--centered">
          <p className="helpText">
            {app.translator.trans('flarum-gdpr.forum.delete_user.text', {
              username: username(this.user),
            })}
          </p>
          {defaultAllowed && (
            <div className="Form-group">
              <Button className="Button Button--primary Button--block" onclick={() => this.defaultErasure()} loading={this.loading} disabled={busy}>
                {app.translator.trans('flarum-gdpr.forum.delete_user.modal_delete_button')}
              </Button>
            </div>
          )}
          {offerMethods && anonymizationAllowed && (
            <div className="Form-group">
              <Button
                className="Button Button--block"
                onclick={() => this.specificErasure('anonymization')}
                loading={this.loadingAnonymization}
                disabled={busy}
              >
                {app.translator.trans('flarum-gdpr.forum.process_erasure.anonymization_button')}
              </Button>
            </div>
          )}
          {offerMethods && deletionAllowed && (
            <div className="Form-group">
              <Button
                className="Button Button--danger Button--block"
                onclick={() => this.specificErasure('deletion')}
                loading={this.loadingDeletion}
                disabled={busy}
              >
                {app.translator.trans('flarum-gdpr.forum.process_erasure.deletion_button')}
              </Button>
            </div>
          )}
          {!anonymizationAllowed && !deletionAllowed && (
            <p className="helpText">{app.translator.trans('flarum-gdpr.forum.delete_user.no_method_enabled')}</p>
          )}
        </Form>
      </div>
    );
  }

  loaded() {
    this.loadingAnonymization = false;
    this.loadingDeletion = false;
    super.loaded();
  }

  defaultErasure() {
    this.loading = true;

    this.erase();
  }

  specificErasure(mode: string) {
    if (mode === 'anonymization') {
      this.loadingAnonymization = true;
    } else {
      this.loadingDeletion = true;
    }

    this.erase({ gdprMode: mode });
  }

  protected erase(body?: { gdprMode: string }) {
    this.user.delete(body).then(() => {
      this.hide();
      this.loaded();
    }, this.loaded.bind(this));
  }
}
