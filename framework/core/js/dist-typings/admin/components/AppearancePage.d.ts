import AdminPage from './AdminPage';
import ItemList from '../../common/utils/ItemList';
import type Mithril from 'mithril';
import { type ColorSchemeData } from '../../common/components/ThemeMode';
export default class AppearancePage extends AdminPage {
    headerInfo(): {
        className: string;
        icon: string;
        title: string | any[];
        description: string | any[];
    };
    content(): (Mithril.Children & {
        itemName: string;
    })[];
    contentItems(): ItemList<Mithril.Children>;
    brandingItems(): ItemList<Mithril.Children>;
    /**
     * The images a theme sets with the Theme extender, with the title of the
     * extension that set each one.
     */
    themeImages(): Record<string, string | null>;
    themeImage(name: string): {
        lockedBy?: string | null;
    };
    /**
     * The pages the installed app can open to: the forum's home page, or one of
     * the pages it can be set to.
     */
    startPageOptions(): Record<string, string>;
    colorItems(): ItemList<Mithril.Children>;
    usersCanChooseColorScheme(): boolean;
    availableColorSchemes(): Mithril.Children;
    availableColorSchemeItems(): ItemList<Mithril.Children>;
    /**
     * Whether a scheme has to be available, or can't be, because of the other
     * choices on this page, and why. `null` when it is up to the admin. The server applies
     * the same rules in `Flarum\Frontend\ColorSchemes::disabled()`.
     */
    fixedColorSchemeAvailability(scheme: string): {
        available: boolean;
        reason: Mithril.Children;
    } | null;
    disabledColorSchemes(): string[];
    setColorSchemeAvailable(scheme: string, available: boolean): void;
    colorSchemeLabel(scheme: ColorSchemeData): Mithril.Children;
    onsaved(): void;
    static register(): void;
}
