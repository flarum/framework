import app from 'flarum/forum/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Avatar from 'flarum/common/components/Avatar';
import Button from 'flarum/common/components/Button';
import username from 'flarum/common/helpers/username';
import HeaderListGroup from 'flarum/forum/components/HeaderListGroup';
import HeaderListItem from 'flarum/forum/components/HeaderListItem';
import type MessageFlagListState from '../states/MessageFlagListState';
import type Mithril from 'mithril';

export interface IMessageFlagListAttrs extends ComponentAttrs {
  state: MessageFlagListState;
}

export default class MessageFlagList<CustomAttrs extends IMessageFlagListAttrs = IMessageFlagListAttrs> extends Component<CustomAttrs> {
  oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.oncreate(vnode);

    this.attrs.state.shown++;
  }

  onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onremove(vnode);

    this.attrs.state.shown--;
  }

  view() {
    const state = this.attrs.state;
    const flags = state.getPages().flatMap((page) => page.items);

    if (!flags.length) return null;

    return (
      <HeaderListGroup label={app.translator.trans('flarum-messages.forum.message_flags.title')}>
        {flags.map((flag) => (
          <HeaderListItem
            className="MessageFlag"
            avatar={<Avatar user={flag.author() || null} />}
            icon="fas fa-flag"
            content={app.translator.trans('flarum-messages.forum.message_flags.item_text', { username: username(flag.author() || null) })}
            excerpt={flag.excerpt()}
            datetime={flag.createdAt()}
            onclick={() => app.modal.show(() => import('./MessageFlagModal'), { flag })}
          />
        ))}
        {state.hasNext() && (
          <Button
            className="Button Button--link"
            loading={state.isLoadingNext()}
            onclick={(e: MouseEvent) => {
              // Keeps the dropdown open.
              e.stopPropagation();
              state.loadNext();
            }}
          >
            {app.translator.trans('flarum-messages.forum.message_flags.load_more_button')}
          </Button>
        )}
      </HeaderListGroup>
    );
  }
}
