import AdminPage from './AdminPage';
import type { IPageAttrs } from '../../common/components/Page';
import type Mithril from 'mithril';
import ItemList from '../../common/utils/ItemList';
import type { SettingsTabConfig } from '../utils/AdminRegistry';
import type { AccessTokenLifetime } from '../AdminApplication';
import { type DurationUnit } from '../../common/utils/duration';
export default class AdvancedPage<CustomAttrs extends IPageAttrs = IPageAttrs> extends AdminPage<CustomAttrs> {
    searchDriverOptions: Record<string, Record<string, string>>;
    urlRequestedModalHasBeenShown: boolean;
    /** Token lifetimes being edited, as typed: seconds alone can't tell an empty field or the chosen unit. */
    protected editedTokenLifetimes: Record<string, {
        value: string;
        unit: DurationUnit;
    }>;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    headerInfo(): {
        className: string;
        icon: string;
        title: string | any[];
        description: string | any[];
    };
    content(vnode: Mithril.Vnode<CustomAttrs, this>): Mithril.Children[];
    settingsTabs(): SettingsTabConfig[];
    pageItems(): ItemList<Mithril.Children>;
    driverLocale(): Record<string, Record<string, string>>;
    sectionItems(): ItemList<Mithril.Children>;
    sessions(): JSX.Element;
    sessionItems(): ItemList<Mithril.Children>;
    sessionConfigOverride(): JSX.Element;
    sessionLifetime(): JSX.Element;
    /**
     * One control per registered token type, so a type added by an extension is
     * configured here alongside the ones core ships.
     */
    sessionTokenLifetimes(): JSX.Element | null;
    tokenLifetimeControl(token: AccessTokenLifetime): JSX.Element;
    /**
     * Empty means the default, which the page doesn't know: `token.lifetime` is what applied when it loaded.
     */
    protected savedTokenLifetime(setting: string, token: AccessTokenLifetime): {
        value: number | string;
        unit: DurationUnit;
    };
    /**
     * Zero never expires, so a length that only rounds to it is sent as typed, for the server to refuse.
     */
    protected tokenLifetimeSetting(value: string, unit: DurationUnit): string;
    sessionCookieControl(): JSX.Element;
    /**
     * A name for a token type. Types core knows about are named properly; one
     * added by an extension falls back to its own identifier rather than going
     * unlabelled.
     */
    tokenTypeLabel(type: string): string;
    tokenTypeHelp(type: string): Mithril.Children;
    durationLabel(seconds: number): string;
    searchDrivers(): JSX.Element;
    maintenance(): JSX.Element;
    queue(): JSX.Element;
    queueItems(): ItemList<Mithril.Children>;
    queuePauseControl(): JSX.Element;
    queueSyncContent(): JSX.Element;
    queueDatabaseContent(): (JSX.Element | JSX.Element[])[];
    queueDatabaseSettings(): ItemList<Mithril.Children>;
    queueCustomContent(): JSX.Element;
    pgsqlSettings(): JSX.Element;
    fontAwesome(): JSX.Element;
    static register(): void;
}
