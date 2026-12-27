import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import extractText from 'flarum/common/utils/extractText';

import ErasureRequestsList from './ErasureRequestsList';

export default class ErasureRequestsPage extends Page {
  oninit(vnode) {
    super.oninit(vnode);

    const title = extractText(app.translator.trans('flarum-gdpr.forum.erasure_requests.title'));

    app.history.push('erasure-requests', title);
    app.setTitle(title);
    app.setTitleCount(0);

    app.erasureRequests.load();

    this.bodyClass = 'App--ErasureRequests';
  }

  view() {
    return (
      <div className="ErasureRequestsPage">
        <ErasureRequestsList state={app.erasureRequests}></ErasureRequestsList>
      </div>
    );
  }
}
