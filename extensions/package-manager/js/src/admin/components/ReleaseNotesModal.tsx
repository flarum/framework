import app from 'flarum/admin/app';
import Modal, { type IInternalModalAttrs } from 'flarum/common/components/Modal';
import Icon from 'flarum/common/components/Icon';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type { Release, ReleaseNotesPayload } from '../types';
import type Mithril from 'mithril';

export interface IReleaseNotesModalAttrs extends IInternalModalAttrs {
  name: string;
  package: string;
  from: string;
  to: string;
}

/**
 * What an update gives you: every GitHub release between the installed
 * version and the one on offer, fetched by the server when this opens.
 */
export default class ReleaseNotesModal extends Modal<IReleaseNotesModalAttrs> {
  loading = true;
  releases: Release[] = [];
  url: string | null = null;
  failed = false;

  oninit(vnode: Mithril.Vnode<IReleaseNotesModalAttrs, this>) {
    super.oninit(vnode);

    app
      .request<ReleaseNotesPayload>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/extension-manager/release-notes',
        params: { package: this.attrs.package },
      })
      .then((data) => {
        this.releases = data.releases || [];
        this.url = data.url || null;
      })
      .catch(() => (this.failed = true))
      .finally(() => {
        this.loading = false;
        m.redraw();
      });
  }

  className() {
    return 'Modal--large ExtensionManager-notesModal';
  }

  title() {
    return app.translator.trans('flarum-extension-manager.admin.release_notes.title', {
      name: this.attrs.name,
      from: this.attrs.from,
      to: this.attrs.to,
    });
  }

  content() {
    return <div className="Modal-body">{this.body()}</div>;
  }

  body(): Mithril.Children {
    if (this.loading) return <LoadingIndicator />;

    const link = this.url ? (
      <p className="ExtensionManager-notesLink">
        <a href={this.url} target="_blank" rel="noopener noreferrer">
          {app.translator.trans('flarum-extension-manager.admin.release_notes.on_github')} <Icon name="fas fa-external-link-alt" />
        </a>
      </p>
    ) : null;

    const releases =
      this.failed || this.releases.length === 0 ? (
        <p>
          {this.failed
            ? app.translator.trans('flarum-extension-manager.admin.release_notes.failed')
            : app.translator.trans('flarum-extension-manager.admin.release_notes.none')}
        </p>
      ) : (
        <div className="ExtensionManager-releases">
          {this.releases.map((r) => (
            <section className="ExtensionManager-release" key={r.tag}>
              <h4>
                <a href={r.url} target="_blank" rel="noopener noreferrer">
                  {r.name}
                </a>
                {r.publishedAt ? (
                  <time datetime={r.publishedAt}>
                    {app.translator.formatDateTime(dayjs(r.publishedAt), 'core.lib.datetime_formats.humanTimeLong')}
                  </time>
                ) : null}
              </h4>
              {/* Cut down to a short list of tags on the server (ReleaseNotes::clean). */}
              {r.html ? (
                <div className="ExtensionManager-releaseBody">{m.trust(r.html)}</div>
              ) : (
                <p className="ExtensionManager-releaseEmpty">{app.translator.trans('flarum-extension-manager.admin.release_notes.empty_release')}</p>
              )}
            </section>
          ))}
        </div>
      );

    return (
      <div>
        {releases}
        {link}
      </div>
    );
  }
}
