import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type { HostCheck, HostReport } from '../types';
export interface HostPanelAttrs extends ComponentAttrs {
    host: HostReport | null;
    onchange?: () => void;
}
declare const MARKS: {
    ok: string;
    warn: string;
    fail: string;
};
/**
 * What this host will and will not let the Extension Manager do, shown before
 * anything is pressed. Each row says what it means, not just what it is.
 *
 * Rows that arrive as keys are translated here; the others arrive as text.
 */
export default class HostPanel extends Component<HostPanelAttrs> {
    phpPath: string | null;
    /** Which button is waiting for the server. */
    saving: 'save' | 'clear' | null;
    view(): Mithril.Children;
    sectionItems(host: HostReport): ItemList<Mithril.Children>;
    checks(host: HostReport): JSX.Element;
    /** One row for each check the server made, named by the check's id, in the server's order with room between them for others. */
    checkItems(host: HostReport): ItemList<Mithril.Children>;
    check(c: HostCheck): JSX.Element;
    /** A row's status: an icon for the eye, its name for a screen reader. */
    mark(status: keyof typeof MARKS): JSX.Element;
    /** Where the admin can point the Extension Manager at the command-line PHP itself. */
    phpSetting(): JSX.Element;
    phpControlItems(): ItemList<Mithril.Children>;
    savePath(): void;
    clearPath(): void;
    save(button: 'save' | 'clear', path: string): void;
}
export {};
