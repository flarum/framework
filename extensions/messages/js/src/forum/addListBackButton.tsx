import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Navigation from 'flarum/common/components/Navigation';
import LinkButton from 'flarum/common/components/LinkButton';
import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

/**
 * Where the list and a conversation take turns, the way back from a
 * conversation is to the list, however it was reached: one back button, as
 * two would lead to different places.
 */
export default function addListBackButton() {
  extend(Navigation.prototype, 'items', function (items: ItemList<Mithril.Children>) {
    if (!app.current.get('dialog') || app.screen().startsWith('desktop') || app.history?.getPrevious()?.name === 'messages') return;

    const back = (
      <LinkButton
        className="Button Navigation-back Button--icon"
        href={app.route('messages')}
        icon="fas fa-chevron-left"
        aria-label={app.translator.trans('flarum-messages.forum.messages_page.title', {}, true)}
        onclick={(e: MouseEvent) => {
          if (e.shiftKey || e.ctrlKey || e.metaKey || e.button === 1) return;
          e.preventDefault();
          toList();
        }}
      />
    );

    items.has('back') ? items.setContent('back', back) : items.add('back', back, 90);
  });
}

/**
 * The list takes the conversation's place in the history, in the browser's
 * and the app's, so that back from the list leads where the member came from
 * rather than into the conversation again.
 */
function toList() {
  const url = app.route('messages');
  const current = app.history.getCurrent();

  if (current) Object.assign(current, { name: 'messages', url });

  m.route.set(url, undefined, { replace: true });
}
