import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';

export interface LoadErrorAttrs extends ComponentAttrs {
  message: Mithril.Children;
  /** The exception's own text. */
  detail?: string | null;
  onretry: () => void;
}

export default class LoadError extends Component<LoadErrorAttrs> {
  view() {
    const { message, detail, onretry } = this.attrs;

    return (
      <>
        <Alert type="error" role="alert" dismissible={false} className="ExtensionManager-alert">
          {message}
          {detail ? <code className="ExtensionManager-alertDetail">{detail}</code> : null}
        </Alert>
        <Button className="Button" onclick={() => onretry()}>
          {app.translator.trans('flarum-extension-manager.admin.page.try_again')}
        </Button>
      </>
    );
  }
}
