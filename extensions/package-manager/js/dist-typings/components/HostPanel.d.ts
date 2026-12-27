import Component, { type ComponentAttrs } from 'flarum/common/Component';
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
    view(): JSX.Element | null;
    check(c: HostCheck): JSX.Element;
    /** A row's status: an icon for the eye, its name for a screen reader. */
    mark(status: keyof typeof MARKS): JSX.Element;
    /** Where the admin can point the Extension Manager at the command-line PHP itself. */
    phpSetting(): JSX.Element;
    save(button: 'save' | 'clear', path: string): void;
}
export {};
