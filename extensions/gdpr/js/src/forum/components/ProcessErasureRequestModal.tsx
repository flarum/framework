import Form from 'flarum/common/components/Form';
import app from 'flarum/forum/app';
import type { IInternalModalAttrs } from 'flarum/common/components/Modal';
import Button from 'flarum/common/components/Button';
import fullTime from 'flarum/common/helpers/fullTime';
import humanTime from 'flarum/common/helpers/humanTime';
import username from 'flarum/common/helpers/username';
import extractText from 'flarum/common/utils/extractText';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import ErasureRequest from 'src/common/models/ErasureRequest';
import UserCard from 'flarum/forum/components/UserCard';
import FormModal from 'flarum/common/components/FormModal';

export interface IProcessErasureRequestModalAttrs extends IInternalModalAttrs {
  request: ErasureRequest;
}

export default class ProcessErasureRequestModal<
  CustomAttrs extends IProcessErasureRequestModalAttrs = IProcessErasureRequestModalAttrs,
> extends FormModal<CustomAttrs> {
  comments!: Stream<string>;
  loadingAnonymization: boolean = false;
  loadingDeletion: boolean = false;
  request!: ErasureRequest;

  /**
   * Whether a failed attempt may have changed whose choice is kept.
   */
  protected outdated: boolean = false;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.request = this.attrs.request;

    this.comments = Stream('');
  }

  className() {
    return 'ProcessErasureRequestModal Modal--medium';
  }

  title() {
    return app.translator.trans('flarum-gdpr.forum.process_erasure.title');
  }

  content() {
    return (
      <div className="Modal-body">
        <Form className="Form--centered">{this.fields().toArray()}</Form>
      </div>
    );
  }

  fields() {
    const items = new ItemList<Mithril.Children>();

    const erasureRequest = this.attrs.request;

    items.add(
      'text',
      <div>
        <UserCard className="UserCard--popover UserCard--gdpr" controlsButtonClassName="Button" user={this.request.user()} />
        <p className="helpText">{app.translator.trans('flarum-gdpr.forum.process_erasure.text', { name: username(this.request.user()) })}</p>
      </div>
    );

    const createdAt = erasureRequest.createdAt();
    const userConfirmedAt = erasureRequest.userConfirmedAt();
    const autoAttempts = erasureRequest.autoAttempts?.() ?? 0;

    items.add(
      'timestamps',
      <div className="helpText">
        {createdAt && <p>{app.translator.trans('flarum-gdpr.forum.process_erasure.requested_at', { date: humanTime(createdAt) })}</p>}
        {userConfirmedAt && (
          <>
            <p>{app.translator.trans('flarum-gdpr.forum.process_erasure.confirmed_at', { date: humanTime(userConfirmedAt) })}</p>
            <p>
              {/* 3 attempts and 30 days match ProcessEraseRequests::MAX_ATTEMPTS and ::days. */}
              {autoAttempts >= 3
                ? app.translator.trans('flarum-gdpr.forum.process_erasure.auto_processing_failed')
                : app.translator.trans('flarum-gdpr.forum.process_erasure.eligible_at', {
                    date: fullTime(new Date(userConfirmedAt.getTime() + 30 * 24 * 60 * 60 * 1000)),
                  })}
            </p>
            {autoAttempts < 3 && this.keptMode(erasureRequest)}
          </>
        )}
      </div>,
      90
    );

    erasureRequest?.reason() &&
      items.add(
        'reason',
        <p className="helpText">
          <code>{erasureRequest.reason()}</code>
        </p>
      );

    items.add(
      'comments',
      <div className="Form-group">
        <textarea
          className="FormControl"
          value={this.comments()}
          bidi={this.comments}
          placeholder={extractText(app.translator.trans('flarum-gdpr.forum.process_erasure.comments_label'))}
        ></textarea>
      </div>
    );

    if (app.forum.attribute('erasureAnonymizationAllowed')) {
      items.add(
        'anonymize',
        <div className="Form-group">
          {Button.component(
            {
              className: 'Button Button--primary Button--block',
              loading: this.loadingAnonymization,
              disabled: this.sending(),
              onclick: () => this.process('anonymization'),
            },
            app.translator.trans('flarum-gdpr.forum.process_erasure.anonymization_button')
          )}
        </div>
      );
    }

    if (app.forum.attribute('erasureDeletionAllowed')) {
      items.add(
        'delete',
        <div className="Form-group">
          {Button.component(
            {
              className: 'Button Button--danger Button--block',
              loading: this.loadingDeletion,
              disabled: this.sending(),
              onclick: () => this.process('deletion'),
            },
            app.translator.trans('flarum-gdpr.forum.process_erasure.deletion_button')
          )}
        </div>
      );
    }

    return items;
  }

  /**
   * The method the scheduled task will use instead of the default one.
   */
  keptMode(request: ErasureRequest): Mithril.Children {
    // While a new choice is sent, the request already holds it.
    if (this.sending() || this.outdated || request.status() !== 'user_confirmed' || !request.modeChosen()) return null;

    const params = { username: username(request.processedBy()) };

    if (request.processedMode() === 'anonymization' && app.forum.attribute('erasureAnonymizationAllowed')) {
      return <p>{app.translator.trans('flarum-gdpr.forum.process_erasure.kept_anonymization', params)}</p>;
    }

    if (request.processedMode() === 'deletion' && app.forum.attribute('erasureDeletionAllowed')) {
      return <p>{app.translator.trans('flarum-gdpr.forum.process_erasure.kept_deletion', params)}</p>;
    }

    return null;
  }

  protected sending(): boolean {
    return this.loadingAnonymization || this.loadingDeletion;
  }

  async process(mode: string) {
    const name = extractText(username(this.request.user()));

    const confirmed = await app.confirm({
      title: app.translator.trans('flarum-gdpr.forum.process_erasure.confirm_title', { name }),
      message: app.translator.trans('flarum-gdpr.forum.process_erasure.confirm', { name, mode }),
      confirmText:
        mode === 'anonymization'
          ? app.translator.trans('flarum-gdpr.forum.process_erasure.anonymization_button')
          : app.translator.trans('flarum-gdpr.forum.process_erasure.deletion_button'),
      danger: true,
    });

    if (!confirmed) return;

    if (mode === 'anonymization') {
      this.loadingAnonymization = true;
    } else {
      this.loadingDeletion = true;
    }

    m.redraw();

    this.request
      .save({ processedMode: mode, processorComment: this.comments() }, { errorHandler: this.onerror.bind(this) })
      .then((erasureRequest) => {
        app.store.remove(erasureRequest);
        app.erasureRequests.handled(erasureRequest);
        this.loadingAnonymization = false;
        this.loadingDeletion = false;
        m.redraw();
        this.hide();
      })
      .catch(() => {
        this.outdated = true;
        this.loadingAnonymization = false;
        this.loadingDeletion = false;
        m.redraw();

        // Another request would remove the page alert that shows this error.
        if (!this.isDismissed()) this.refreshRequest();
      });
  }

  protected refreshRequest() {
    const user = this.request.user();

    if (!user) return;

    app.store.find('users', user.id()!, { include: 'erasureRequest.processedBy' }, { errorHandler: () => {} }).then(
      () => {
        this.outdated = false;
        m.redraw();
      },
      () => {}
    );
  }
}
