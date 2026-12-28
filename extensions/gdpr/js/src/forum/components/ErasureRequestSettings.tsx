import app from 'flarum/forum/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type User from 'flarum/common/models/User';
import type ErasureRequest from '../../common/models/ErasureRequest';
import RequestErasureModal from './RequestErasureModal';

export interface IErasureRequestSettingsAttrs extends ComponentAttrs {
  user: User;
}

export default class ErasureRequestSettings<
  CustomAttrs extends IErasureRequestSettingsAttrs = IErasureRequestSettingsAttrs,
> extends Component<CustomAttrs> {
  view() {
    return <div className="Form-group gdprErasure-container">{this.items(this.openRequest()).toArray()}</div>;
  }

  openRequest(): ErasureRequest | null {
    const request = this.attrs.user.erasureRequest();

    return request && request.isOpen() ? request : null;
  }

  items(request: ErasureRequest | null): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('help', <p className="helpText">{this.helpText(request)}</p>, 20);
    items.add('button', this.button(request), 10);

    return items;
  }

  helpText(request: ErasureRequest | null): Mithril.Children {
    if (request) {
      return app.translator.trans(`flarum-gdpr.forum.request_erasure.status.${request.statusForUser()}`);
    }

    return app.translator.trans('flarum-gdpr.forum.settings.request_erasure_help');
  }

  button(request: ErasureRequest | null): Mithril.Children {
    return (
      <Button
        className="Button Button-gdprErasure"
        icon={request ? 'fas fa-user-clock' : 'fas fa-user-minus'}
        onclick={() => app.modal.show(RequestErasureModal)}
      >
        {app.translator.trans(
          request ? 'flarum-gdpr.forum.settings.view_erasure_request_button' : 'flarum-gdpr.forum.settings.request_erasure_button'
        )}
      </Button>
    );
  }
}
