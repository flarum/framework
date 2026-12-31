import AdminPage from './AdminPage';
import ItemList from '../../common/utils/ItemList';
import type Mithril from 'mithril';
import type { IPageAttrs } from '../../common/components/Page';
import type { SettingsTabConfig } from '../utils/AdminRegistry';
import { type ColorSchemeData } from '../../common/components/ThemeMode';
export default class AppearancePage extends AdminPage {
    headerInfo(): {
        className: string;
        icon: string;
        title: string | any[];
        description: string | any[];
    };
    content(vnode: Mithril.Vnode<IPageAttrs, this>): Mithril.Children[];
    settingsTabs(): SettingsTabConfig[];
    pageItems(): ItemList<Mithril.Children>;
    contentItems(): ItemList<Mithril.Children>;
    themeOptionItems(): ItemList<Mithril.Children>;
    brandingItems(): ItemList<Mithril.Children>;
    /**
     * The images a theme sets with the Theme extender, with the title of the
     * extension that set each one.
     */
    themeImages(): Record<string, string | null>;
    themeImage(name: string): {
        lockedBy?: string | null;
    };
    phoneHeaderLogo(): Mithril.Children;
    openAsApp(): Mithril.Children;
    /**
     * A switch that is locked while an extension decides it with the Theme extender.
     */
    themeSwitch(setting: string, label: Mithril.Children, help: Mithril.Children, forced: {
        state: boolean;
        owner: string | null;
    } | null | undefined): Mithril.Children;
    /**
     * The pages the installed app can open to: the forum's home page, or one of
     * the pages it can be set to.
     */
    startPageOptions(): Record<string, string>;
    colorItems(): ItemList<Mithril.Children>;
    usersCanChooseColorScheme(): boolean;
    colorSchemes(): Mithril.Children;
    colorSchemeItems(): ItemList<Mithril.Children>;
    colorSchemeOffer(scheme: ColorSchemeData): Mithril.Children;
    /**
     * Why a scheme is always or never offered, because of the other choices on
     * this page. `null` when it is up to the admin. The server applies the same
     * rules in `Flarum\Frontend\ColorSchemes::disabled()`.
     */
    fixedColorSchemeNote(scheme: string): Mithril.Children;
    disabledColorSchemes(): string[];
    setColorSchemeAvailable(scheme: string, available: boolean): void;
    colorSchemeLabel(scheme: ColorSchemeData): Mithril.Children;
    onsaved(): void;
    static register(): void;
}
