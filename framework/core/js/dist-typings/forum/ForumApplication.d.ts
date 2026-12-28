import type Mithril from 'mithril';
import History from './utils/History';
import Pane from './utils/Pane';
import { type ILogoAttrs } from './components/Logo';
import { ForumRoutes } from './routes';
import Application, { ApplicationData } from '../common/Application';
import NotificationListState from './states/NotificationListState';
import GlobalSearchState from './states/GlobalSearchState';
import DiscussionListState from './states/DiscussionListState';
import ComposerState from './states/ComposerState';
import type Notification from './components/Notification';
import type Post from './components/Post';
import type Discussion from '../common/models/Discussion';
import type NotificationModel from '../common/models/Notification';
import type PostModel from '../common/models/Post';
import SearchManager from '../common/SearchManager';
export interface ForumApplicationData extends ApplicationData {
}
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
    notificationComponents: Record<string, ComponentClass<{
        notification: NotificationModel;
    }, Notification<{
        notification: NotificationModel;
    }>>>;
    /**
     * A map of notification types to the resolvers that pick their group.
     */
    notificationGroups: Record<string, NotificationGroupResolver>;
    /**
     * A map of post types to their components.
     */
    postComponents: Record<string, ComponentClass<{
        post: PostModel;
    }, Post<{
        post: PostModel;
    }>>>;
    /**
     * An object which controls the state of the page's side pane.
     */
    pane: Pane | null;
    /**
     * The app's history stack, which keeps track of which routes the user visits
     * so that they can easily navigate back to the previous route.
     */
    history: History;
    /**
     * An object which controls the state of the user's notifications.
     */
    notifications: NotificationListState;
    /**
     * An object which stores the global search state and manages search capabilities.
     */
    search: SearchManager<GlobalSearchState>;
    /**
     * An object which controls the state of the composer.
     */
    composer: ComposerState;
    /**
     * An object which controls the state of the cached discussion list, which
     * is used in the index page and the slideout pane.
     */
    discussions: DiscussionListState;
    route: typeof Application.prototype.route & ForumRoutes;
    data: ForumApplicationData;
    constructor();
    /**
     * @inheritdoc
     */
    mount(): void;
    protected mountLogos(): void;
    protected mountLogo(link: HTMLElement | null, onclick: () => void, attrs?: ILogoAttrs): void;
    protected watchPhoneTitleRow(): void;
    goHome(): void;
    /**
     * Check whether or not the user is currently viewing a discussion.
     */
    viewingDiscussion(discussion: Discussion): boolean;
    /**
     * Whether we have already alerted the user that the forum's assets have been
     * updated since they loaded the page. Ensures the prompt is shown only once.
     */
    private assetsRevisionAlertShown;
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
    checkAssetsRevision(serverRevision: string | null): void;
}
