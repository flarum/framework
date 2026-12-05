import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Navigation from 'flarum/common/components/Navigation';
import LinkButton from 'flarum/common/components/LinkButton';
import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

/**
 * Where the list and a conversation take turns, the header's back button
 * leads from the conversation to the list, wherever it was opened from. The
 * page has no back button of its own: two of them would lead to different places.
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
      />
    );

    items.has('back') ? items.setContent('back', back) : items.add('back', back, 90);
  });
}
