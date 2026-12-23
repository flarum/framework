import { AdminRoutes } from './routes';
import Application, { ApplicationData } from '../common/Application';
import AdminRegistry from './utils/AdminRegistry';
import IHistory from '../common/IHistory';
import SearchManager from '../common/SearchManager';
import SearchState from '../common/states/SearchState';
import GeneralSearchIndex from './states/GeneralSearchIndex';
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
export declare enum DatabaseDriver {
    MySQL = "MySQL",
    MariaDB = "MariaDB",
    PostgreSQL = "PostgreSQL",
    SQLite = "SQLite"
}
export interface DatabaseVersionStatus {
    status: 'ok' | 'below_recommended';
    server: string;
    version: string;
    recommended: string;
}
export interface AdminApplicationData extends ApplicationData {
    extensions: Record<string, Extension>;
    installedPackages: string[];
    settings: Record<string, string>;
    modelStatistics: Record<string, {
        total: number;
    }>;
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
    queueBacklog: {
        age: number;
        queue: string;
    } | null;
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
export default class AdminApplication extends Application {
    /**
     * Stores the available settings, permissions, and custom pages of the app.
     * Allows the global search to find these items.
     *
     * @internal
     */
    registry: AdminRegistry;
    extensionCategories: Record<string, number>;
    history: IHistory;
    search: SearchManager<SearchState>;
    /**
     * Custom settings and custom permissions do not go through the registry.
     * The general index is used to manually add these items to be picked up by the search.
     */
    generalIndex: GeneralSearchIndex;
    /**
     * Settings are serialized to the admin dashboard as strings.
     * Additional encoding/decoding is possible, but must take
     * place on the client side.
     *
     * @inheritdoc
     */
    data: AdminApplicationData;
    route: typeof Application.prototype.route & AdminRoutes;
    constructor();
    protected runBeforeMount(): void;
    /**
     * @inheritdoc
     */
    mount(): void;
    getRequiredPermissions(permission: string): string[];
}
