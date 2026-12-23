import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import extractText from 'flarum/common/utils/extractText';

import FlagList from './FlagList';

/**
 * The `FlagsPage` component shows the flags list. It is only
 * used on mobile devices where the flags dropdown is within the drawer.
 */
export default class FlagsPage extends Page {
  oninit(vnode) {
    super.oninit(vnode);

    const title = extractText(app.translator.trans('flarum-flags.forum.flagged_posts.title'));

    app.history.push('flags', title);
    app.setTitle(title);
    app.setTitleCount(0);

    app.flags.load();

    this.bodyClass = 'App--flags';
  }

  view() {
    return (
      <div className="FlagsPage">
        <FlagList state={app.flags}></FlagList>
      </div>
    );
  }
}
