import HeaderPrimary from './components/HeaderPrimary';
import HeaderSecondary from './components/HeaderSecondary';
import routes, { AdminRoutes } from './routes';
import Application, { ApplicationData } from '../common/Application';
import Navigation from '../common/components/Navigation';
import AdminNav from './components/AdminNav';
import AdminRegistry from './utils/AdminRegistry';
import IHistory from '../common/IHistory';
import SearchManager from '../common/SearchManager';
import type { ExternalAssetSource, ExternalAssetType } from '../common/ExternalAssetManager';
import SearchState from '../common/states/SearchState';
import app from './app';
import BasicsPage from './components/BasicsPage';
import GeneralSearchIndex from './states/GeneralSearchIndex';
import AppearancePage from './components/AppearancePage';
import MailPage from './components/MailPage';
import AdvancedPage from './components/AdvancedPage';
import PermissionsPage from './components/PermissionsPage';

export interface Extension {
  id: string;
  name: string;
  version: string;
  commit?: string | null;
  description?: string;
  icon?: {
    name: string;
    [key: string]: string;
  };
  links: {
    authors?: {
      name?: string;
      link?: string;
    }[];
    discuss?: string;
    documentation?: string;
    support?: string;
    website?: string;
    donate?: string;
    source?: string;
  };
  extra: {
    'flarum-extension': {
      title: string;
      category?: string;
      'database-support'?: string[];
    };
  };
  require?: Record<string, string>;
  suggest?: Record<string, string>;
  abandoned?: boolean | string;
}

export enum DatabaseDriver {
  MySQL = 'MySQL',
  MariaDB = 'MariaDB',
  PostgreSQL = 'PostgreSQL',
  SQLite = 'SQLite',
}

export interface DatabaseVersionStatus {
  // A running install is always at or above the hard minimum, so the backend
  // only ever reports these two states to the admin frontend.
  status: 'ok' | 'below_recommended';
  server: string;
  version: string;
  recommended: string;
}

export interface AdminApplicationData extends ApplicationData {
  extensions: Record<string, Extension>;
  installedPackages: string[];
  settings: Record<string, string>;
  modelStatistics: Record<string, { total: number }>;
  displayNameDrivers: string[];
  avatarDrivers: string[];
  slugDrivers: Record<string, string[]>;
  searchDrivers: Record<string, string[]>;
  permissions: Record<string, string[]>;
  maintenanceByConfig: boolean;
  safeModeExtensions?: string[] | null;
  safeModeExtensionsConfig?: string[] | null;
  announcementsDisabled: boolean;
  streamingWarningDisabled: boolean;

  fontawesomeByConfig: boolean;
  fontawesomeConfig?: {
    source: string;
    cdn_url: string | null;
    kit_url: string | null;
  };

  externalAssetsAdmin?: ExternalAssetsAdminData;

  dbDriver: DatabaseDriver;
  dbVersion: string;
  dbDriverMismatch: string | null;
  dbVersionStatus: DatabaseVersionStatus | null;
  dbOptions: Record<string, string>;
  phpVersion: string;
  queueDriver: string;
  pausedQueues: string[];
  knownQueues: string[];
  schedulerStatus: string;
  schedulerState: 'active' | 'inactive' | 'never-run';
  /** A database queue job that has been due for 5 minutes or more without a worker picking it up: how long, in seconds, and its queue. */
  queueBacklog: { age: number; queue: string } | null;
  /** Whether a queue worker is known to be running, whatever started it. */
  queueWorkerActive: boolean;
  sessionDriver: string;
  imageDriver: string;

  sessionByConfig: boolean;
  sessionLifetime: number;
  sessionCookieExpiresOnClose: boolean;
  accessTokenLifetimes: AccessTokenLifetime[];

  /**
   * The sort options each resource offers, keyed by resource type, and within
   * that by the alias that appears in a URL. Mirrors what the forum receives,
   * so admin UI can offer sorting without keeping its own copy of the list.
   */
  sortMaps: Record<string, Record<string, string>>;
}

export interface AccessTokenLifetime {
  /** The type the token class declares, e.g. `session` or `session_remember`. */
  type: string;
  /** How long tokens of this type last, in seconds. Zero means they never expire. */
  lifetime: number;
}

export interface ExternalAssetAdminItem {
  id: string;
  type: ExternalAssetType;
  label: string | null;
  extension: string | null;
  frontends: string[];
  defaultSources: ExternalAssetSource[];
}

export interface ExternalAssetsAdminData {
  assets: ExternalAssetAdminItem[];
  byConfig: boolean;
  config?: {
    overrides: Record<string, ExternalAssetSource[]>;
    timeout: number | null;
  };
}

export default class AdminApplication extends Application {
  /**
   * Stores the available settings, permissions, and custom pages of the app.
   * Allows the global search to find these items.
   *
   * @internal
   */
  registry = new AdminRegistry();

  extensionCategories: Record<string, number> = {
    feature: 30,
    theme: 20,
    'forum-widget': 15,
    language: 10,
  };

  history: IHistory = {
    canGoBack: () => true,
    getCurrent: () => null,
    getPrevious: () => null,
    push: () => {},
    backUrl: () => this.forum.attribute<string>('baseUrl'),
    back: function () {
      window.location.assign(this.backUrl());
    },
    home: () => {},
  };

  search: SearchManager<SearchState> = new SearchManager(new SearchState());

  /**
   * Custom settings and custom permissions do not go through the registry.
   * The general index is used to manually add these items to be picked up by the search.
   */
  generalIndex: GeneralSearchIndex = new GeneralSearchIndex();

  /**
   * Settings are serialized to the admin dashboard as strings.
   * Additional encoding/decoding is possible, but must take
   * place on the client side.
   *
   * @inheritdoc
   */

  data!: AdminApplicationData;

  route: typeof Application.prototype.route & AdminRoutes;

  constructor() {
    super();

    routes(this);

    this.route = (Object.getPrototypeOf(Object.getPrototypeOf(this)) as Application).route.bind(this);
  }

  protected runBeforeMount(): void {
    BasicsPage.register();
    AppearancePage.register();
    MailPage.register();
    AdvancedPage.register();
    PermissionsPage.register();

    super.runBeforeMount();
  }

  /**
   * @inheritdoc
   */
  mount() {
    // Mithril does not render the home route on https://example.com/admin, so
    // we need to go to https://example.com/admin#/ explicitly.
    if (!document.location.hash) document.location.hash = '#/';

    m.route.prefix = '#';
    super.mount();

    m.mount(document.getElementById('app-navigation')!, {
      view: () => <Navigation className="App-backControl" drawer />,
    });
    m.mount(document.getElementById('header-navigation')!, Navigation);
    m.mount(document.getElementById('header-primary')!, HeaderPrimary);
    m.mount(document.getElementById('header-secondary')!, HeaderSecondary);
    m.mount(document.getElementById('admin-navigation')!, AdminNav);
  }

  getRequiredPermissions(permission: string) {
    const required = [];

    if (permission === 'startDiscussion' || permission.indexOf('discussion.') === 0) {
      required.push('viewForum');
    }
    if (permission === 'discussion.delete') {
      required.push('discussion.hide');
    }
    if (permission === 'discussion.deletePosts') {
      required.push('discussion.hidePosts');
    }
    if (permission === 'user.editGroups') {
      required.push('viewHiddenGroups');
    }

    return required;
  }
}
