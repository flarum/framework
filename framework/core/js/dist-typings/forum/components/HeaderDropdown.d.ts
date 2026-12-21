import Dropdown from '../../common/components/Dropdown';
import type { IDropdownAttrs } from '../../common/components/Dropdown';
import type Mithril from 'mithril';
import type { TooltipAttrs } from '../../common/components/Tooltip';
export interface IHeaderDropdownAttrs extends IDropdownAttrs {
    state: any;
}
export default abstract class HeaderDropdown<CustomAttrs extends IHeaderDropdownAttrs = IHeaderDropdownAttrs> extends Dropdown<CustomAttrs> {
    static initAttrs(attrs: IHeaderDropdownAttrs): void;
    protected getButtonTooltip(button: Mithril.Vnode<any, any>): TooltipAttrs;
    getButton(children: Mithril.ChildArray): Mithril.Vnode<any, any>;
    /**
     * Bootstrap opens a closed dropdown on Space, ↑ and ↓ from a keydown handler
     * on the document. It does so with a click that it cancels, so the browser
     * never clicks the button and `onclick` doesn't run.
     */
    onkeydown(e: KeyboardEvent): void;
    getButtonContent(): Mithril.ChildArray;
    getMenu(): JSX.Element;
    menuClick(e: MouseEvent): void;
    /**
     * On phones the header stays in the drawer as it slides away. Check the
     * width as well because the drawer already reports itself closed while
     * its controls can still receive a second tap or key press.
     */
    inDrawer(): boolean;
    onclick(e?: MouseEvent): void;
    abstract getNewCount(): number;
    abstract getUnreadCount(): number;
    abstract getContent(): Mithril.Children;
    abstract goToRoute(): void;
}
