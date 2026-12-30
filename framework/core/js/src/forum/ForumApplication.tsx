import type Mithril from 'mithril';
import app from './app';

import History from './utils/History';
import Pane from './utils/Pane';
import DiscussionPage from './components/DiscussionPage';
import Logo, { type ILogoAttrs } from './components/Logo';
import HeaderPrimary from './components/HeaderPrimary';
import HeaderSecondary from './components/HeaderSecondary';
import DiscussionRenamedNotification from './components/DiscussionRenamedNotification';
import CommentPost from './components/CommentPost';
import DiscussionRenamedPost from './components/DiscussionRenamedPost';
import routes, { ForumRoutes, makeRouteHelpers } from './routes';
import Application, { ApplicationData } from '../common/Application';
import Button from '../common/components/Button';
import Navigation from '../common/components/Navigation';
import NotificationListState from './states/NotificationListState';
import GlobalSearchState from './states/GlobalSearchState';
import DiscussionListState from './states/DiscussionListState';
import ComposerState from './states/ComposerState';
import isSafariMobile from './utils/isSafariMobile';
import registerServiceWorker from './utils/registerServiceWorker';
import isOpenedAsApp from './utils/isOpenedAsApp';
import routeInternalLinks from './utils/routeInternalLinks';

import type Notification from './components/Notification';
import type Post from './components/Post';
import type Discussion from '../common/models/Discussion';
import type NotificationModel from '../common/models/Notification';
import type PostModel from '../common/models/Post';
import extractText from '../common/utils/extractText';
import drainPrefetchQueue from '../common/utils/drainPrefetchQueue';
import Notices from './components/Notices';
import Footer from './components/Footer';
import SearchManager from '../common/SearchManager';
import homepageAddress from './utils/homepageAddress';
import type PhoneTitleRow from './utils/PhoneTitleRow';

export interface ForumApplicationData extends ApplicationData {}

export interface NotificationGroup {
  /**
   * Notifications on the same page of the list whose groups have the same key
   * are listed together. Prefix it with your extension's ID unless you mean to
   * share a group with another extension.
   */
  key: string;
  label: Mithril.Children;
  /**
   * A forum path from `app.route()`, or a full URL. Without one, the header
   * isn't a link.
   */
  href?: string;
  badges?: Mithril.Children[];
}

/**
 * Returns the group a notification is listed in, or nothing to list it with
 * its discussion (or, without one, under the forum title).
 */
export type NotificationGroupResolver = (notification: NotificationModel) => NotificationGroup | null | undefined;

export default class ForumApplication extends Application {
  /**
   * A map of notification types to their components.
   */
  notificationComponents: Record<string, ComponentClass<{ notification: NotificationModel }, Notification<{ notification: NotificationModel }>>> = {
    discussionRenamed: DiscussionRenamedNotification,
  };

  /**
   * A map of notification types to the resolvers that pick their group.
   */
  notificationGroups: Record<string, NotificationGroupResolver> = {};

  /**
   * A map of post types to their components.
   */
  postComponents: Record<string, ComponentClass<{ post: PostModel }, Post<{ post: PostModel }>>> = {
    comment: CommentPost,
    discussionRenamed: DiscussionRenamedPost,
  };

  /**
   * An object which controls the state of the page's side pane.
   */
  pane: Pane | null = null;

  /**
   * The app's history stack, which keeps track of which routes the user visits
   * so that they can easily navigate back to the previous route.
   */
  history: History = new History();

  /**
   * An object which controls the state of the user's notifications.
   */
  notifications: NotificationListState = new NotificationListState();

  /**
   * An object which stores the global search state and manages search capabilities.
   */
  search: SearchManager<GlobalSearchState> = new SearchManager(new GlobalSearchState());

  /**
   * An object which controls the state of the composer.
   */
  composer: ComposerState = new ComposerState();

  /**
   * An object which controls the state of the cached discussion list, which
   * is used in the index page and the slideout pane.
   */
  discussions: DiscussionListState = new DiscussionListState({});

  route: typeof Application.prototype.route & ForumRoutes;

  data!: ForumApplicationData;

  constructor() {
    super();

    routes(this);

    this.route = Object.assign((Object.getPrototypeOf(Object.getPrototypeOf(this)) as Application).route.bind(this), makeRouteHelpers(this));
  }

  /**
   * @inheritdoc
   */
  mount() {
    // Get the configured default route and update that route's path to be '/'.
    // Push the homepage as the first route, so that the user will always be
    // able to click on the 'back' button to go home, regardless of which page
    // they started on.
    const defaultRoute = this.forum.attribute<string>('defaultRoute');
    let defaultAction = 'index';

    for (const i in this.routes) {
      if (this.routes[i].path === defaultRoute) defaultAction = i;
    }

    this.routes[defaultAction].path = '/';
    this.history.push(defaultAction, extractText(this.translator.trans('core.forum.header.back_to_index_tooltip')), '/');

    this.pane = new Pane(document.getElementById('app'));

    m.route.prefix = '';

    const homepage = homepageAddress(window.location, this.forum.attribute('basePath'), defaultRoute);
    if (homepage) window.history.replaceState(window.history.state, '', homepage);

    super.mount(this.forum.attribute('basePath'));

    // We mount navigation and header components after the page, so components
    // like the back button can access the updated state when rendering.
    m.mount(document.getElementById('app-navigation')!, {
      view: () => <Navigation className="App-backControl" drawer />,
    });
    m.mount(document.getElementById('header-navigation')!, Navigation);
    m.mount(document.getElementById('header-primary')!, HeaderPrimary);
    m.mount(document.getElementById('header-secondary')!, HeaderSecondary);
    m.mount(document.getElementById('notices')!, Notices);
    m.mount(document.getElementById('footer')!, Footer);

    // Registered before the listeners below, which are bound to elements that
    // are not on every page — so a missing one cannot stop this from running.
    routeInternalLinks();

    this.mountLogos();

    if (document.querySelector('.App--phoneHeaderLogo')) this.watchPhoneTitleRow();

    if (isSafariMobile()) {
      $(() => {
        $('.App').addClass('mobile-safari');
      });
    }

    registerServiceWorker(this.forum.attribute('basePath'), this.forum.attribute<boolean>('serviceWorker'));

    if (isOpenedAsApp()) {
      flarum.reg
        .inBackground(() => import('./utils/pullToRefresh'))
        .then(({ default: pullToRefresh }) => pullToRefresh())
        .catch((error) => console.error('Could not load pull-to-refresh:', error));
    }

    // Once the app is mounted, warm any registered code-split chunks in the
    // background so later navigations don't pay for them on the critical path.
    drainPrefetchQueue(this.prefetch);
  }

  protected mountLogos(): void {
    this.mountLogo(document.getElementById('home-link'), () => this.goHome());

    this.mountLogo(
      document.querySelector('.App--phoneHeaderLogo > .App-phoneLogo > a'),
      () => {
        // Extensions follow the logo by listening for clicks on #home-link, so
        // a tap on the phone header's counts as one.
        const homeLink = document.getElementById('home-link');

        homeLink ? homeLink.click() : this.goHome();
      },
      { phone: true }
    );
  }

  protected mountLogo(link: HTMLElement | null, onclick: () => void, attrs: ILogoAttrs = {}): void {
    if (!link) return;

    // Until an extension changes it, it would render what the server did, which
    // themes and extensions may have changed or hold on to.
    if (Logo.isChanged()) m.mount(link, { view: () => <Logo {...attrs} /> });

    // We do not want it to register if the user is opening it in a new tab.
    link.addEventListener('click', (e) => {
      if (e.ctrlKey || e.metaKey || e.button === 1) return;
      e.preventDefault();
      onclick();
    });
  }

  protected watchPhoneTitleRow(): void {
    const phone = this.drawer.drawerAvailableMediaQuery;
    let titleRow: PhoneTitleRow | undefined;

    const update = () => {
      if (titleRow) {
        phone.matches ? titleRow.start() : titleRow.stop();
      } else if (phone.matches) {
        // @todo: import this statically once the phone header's logo is on by
        // default. It is split out because few forums need it while it's off.
        flarum.reg
          .inBackground(() => import('./utils/PhoneTitleRow'))
          .then(({ default: PhoneTitleRow }) => {
            titleRow ??= new PhoneTitleRow();
            update();
          })
          .catch((error) => console.error('Could not load the phone title row:', error));
      }
    };

    phone.addEventListener('change', update);
    update();
  }

  public goHome(): void {
    this.history.home();

    // Reload the current user so that their unread notification count is refreshed.
    // If that fails, the request has shown its own error.
    const userId = this.session.user?.id();
    if (userId) {
      this.store.find('users', userId).catch(() => {});
      m.redraw();
    }
  }

  /**
   * Check whether or not the user is currently viewing a discussion.
   */
  public viewingDiscussion(discussion: Discussion): boolean {
    return this.current.matches(DiscussionPage, { discussion });
  }

  /**
   * Whether we have already alerted the user that the forum's assets have been
   * updated since they loaded the page. Ensures the prompt is shown only once.
   */
  private assetsRevisionAlertShown = false;

  /**
   * When the server reports an asset revision (on an API response) that differs
   * from the one this page booted with, the forum's JS/CSS has been rebuilt since
   * load. Prompt the user to reload to pick up the new assets, at most once.
   *
   * Both values are produced server-side (see `AssetsRevision`), so they are
   * directly comparable regardless of which versioner the forum uses.
   *
   * Public so the realtime extension can call it with a pushed revision token.
   */
  public checkAssetsRevision(serverRevision: string | null): void {
    const bootedRevision = this.data?.assetsRevision;

    if (!serverRevision || !bootedRevision || serverRevision === bootedRevision || this.assetsRevisionAlertShown) {
      return;
    }

    this.assetsRevisionAlertShown = true;

    this.alerts.show(
      {
        type: 'warning',
        dismissible: true,
        controls: [
          <Button className="Button Button--link" onclick={() => window.location.reload()}>
            {app.translator.trans('core.lib.assets_updated.reload_button')}
          </Button>,
        ],
      },
      app.translator.trans('core.lib.assets_updated.message')
    );
  }
}
