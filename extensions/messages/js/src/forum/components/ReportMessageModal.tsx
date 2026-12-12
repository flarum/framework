import app from 'flarum/forum/app';
import FormModal, { type IFormModalAttrs } from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import Stream from 'flarum/common/utils/Stream';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type DialogMessage from '../../common/models/DialogMessage';

export interface IReportMessageModalAttrs extends IFormModalAttrs {
  message: DialogMessage;
}

/** How many messages either side the reporter may share; the server's limit. */
const CONTEXT = 5;

/** Moderators get only what the reporter chooses to share here. */
export default class ReportMessageModal<CustomAttrs extends IReportMessageModalAttrs = IReportMessageModalAttrs> extends FormModal<CustomAttrs> {
  protected success = false;
  protected reason = Stream('');
  protected reasonDetail = Stream('');
  protected includeContext = Stream(false);

  className() {
    return 'ReportMessageModal Modal--medium';
  }

  title() {
    return app.translator.trans('flarum-messages.forum.report_message.title');
  }

  content() {
    if (this.success) {
      return (
        <div className="Modal-body">
          <Form className="Form--centered">
            <p className="helpText">{app.translator.trans('flarum-messages.forum.report_message.confirmation_message')}</p>
            <div className="Form-group Form-controls">
              <Button className="Button Button--primary Button--block" onclick={this.hide.bind(this)}>
                {app.translator.trans('flarum-messages.forum.report_message.dismiss_button')}
              </Button>
            </div>
          </Form>
        </div>
      );
    }

    return (
      <div className="Modal-body">
        <Form className="Form--centered">
          <div className="Form-group">
            <div>{this.reasons().toArray()}</div>
          </div>

          <div className="Form-group">
            <label className="checkbox">
              <input
                type="checkbox"
                checked={this.includeContext()}
                onchange={(e: Event) => this.includeContext((e.target as HTMLInputElement).checked)}
              />
              {app.translator.trans('flarum-messages.forum.report_message.include_context_label')}
            </label>
            <p className="helpText">
              {app.translator.trans(
                this.includeContext()
                  ? 'flarum-messages.forum.report_message.include_context_help'
                  : 'flarum-messages.forum.report_message.message_only_help',
                { count: CONTEXT }
              )}
            </p>
          </div>

          <div className="Form-group Form-controls">
            <Button className="Button Button--primary Button--block" type="submit" loading={this.loading} disabled={!this.reason()}>
              {app.translator.trans('flarum-messages.forum.report_message.submit_button')}
            </Button>
          </div>
        </Form>
      </div>
    );
  }

  reasons(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const guidelinesUrl = app.forum.attribute<string | null>('guidelinesUrl');

    items.add(
      'inappropriate',
      this.reasonOption(
        'inappropriate',
        app.translator.trans('flarum-flags.forum.flag_post.reason_inappropriate_label'),
        guidelinesUrl
          ? app.translator.trans('flarum-messages.forum.report_message.reason_inappropriate_text', { a: <a href={guidelinesUrl} target="_blank" /> })
          : app.translator.trans('flarum-messages.forum.report_message.reason_inappropriate_text_no_guidelines')
      ),
      60
    );

    items.add(
      'spam',
      this.reasonOption(
        'spam',
        app.translator.trans('flarum-flags.forum.flag_post.reason_spam_label'),
        app.translator.trans('flarum-messages.forum.report_message.reason_spam_text')
      ),
      50
    );

    items.add('other', this.reasonOption('other', app.translator.trans('flarum-flags.forum.flag_post.reason_other_label')), 10);

    return items;
  }

  protected reasonOption(value: string, label: Mithril.Children, text?: Mithril.Children): Mithril.Children {
    return (
      <label className="checkbox">
        <input type="radio" name="reason" checked={this.reason() === value} value={value} onclick={() => this.reason(value)} />
        <strong>{label}</strong>
        {text}
        {this.reason() === value && (
          <textarea
            className="FormControl"
            name="reasonDetail"
            placeholder={app.translator.trans(
              value === 'other'
                ? 'flarum-messages.forum.report_message.reason_other_placeholder'
                : 'flarum-flags.forum.flag_post.reason_details_placeholder'
            )}
            value={this.reasonDetail()}
            oninput={(e: InputEvent) => this.reasonDetail((e.target as HTMLTextAreaElement).value)}
          />
        )}
      </label>
    );
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    if (this.loading) return;

    this.loading = true;

    app.store
      .createRecord('dialog-message-flags')
      .save(
        {
          reason: this.reason() === 'other' ? null : this.reason(),
          reasonDetail: this.reasonDetail(),
          includeContext: this.includeContext(),
          relationships: { message: this.attrs.message },
        },
        { errorHandler: this.onerror.bind(this) }
      )
      .then(() => {
        this.success = true;
      })
      .catch(() => {})
      .then(this.loaded.bind(this));
  }
}
