import app from '../../common/app';
import Component, { ComponentAttrs } from '../Component';
import listItems, { ModdedChildrenWithItemName } from '../helpers/listItems';
import extractText from '../utils/extractText';
import type Mithril from 'mithril';
import Tooltip, { type TooltipAttrs } from './Tooltip';
import Icon from './Icon';

// `flarum-tsconfig` stops at the ES2020 lib; `Intl.Segmenter` is in `es2022.intl`.
type WordSegmenter = { segment(text: string): Iterable<{ segment: string }> };
const Segmenter = (Intl as unknown as { Segmenter?: new (locale?: string, options?: { granularity: 'word' }) => WordSegmenter }).Segmenter;

let cachedLocale: { lang: string; locale?: string; segmenter?: WordSegmenter } | undefined;

function documentLocale() {
  const lang = document.documentElement.lang;

  if (cachedLocale?.lang !== lang) {
    let locale: string | undefined;

    // Language packs may set a tag `Intl` rejects (e.g. `pt_BR`), which would throw while rendering.
    try {
      locale = Intl.getCanonicalLocales(lang || [])[0];
    } catch {}

    cachedLocale = { lang, locale, segmenter: Segmenter && new Segmenter(locale, { granularity: 'word' }) };
  }

  return cachedLocale;
}

/**
 * Words and symbols, without whitespace. Segmentation finds the words in
 * scripts written without spaces; symbols stay so that "C++" is not "C".
 */
function tokens(text: string): string[] {
  const { locale, segmenter } = documentLocale();
  const value = text.toLocaleLowerCase(locale);
  const parts = segmenter
    ? Array.from(segmenter.segment(value), (part) => part.segment)
    : (value.match(/[\p{L}\p{M}\p{N}]+(?:[.,'’][\p{L}\p{M}\p{N}]+)*|\S/gu) ?? []);

  return parts.filter((part) => part.trim());
}

/**
 * Whether `needle` appears in `text` as whole tokens, so that a label such as
 * "P" is not taken as already part of "Select text type".
 */
function containsTokens(text: string, needle: string): boolean {
  const haystack = tokens(text);
  const sequence = tokens(needle);

  return haystack.some((_, start) => sequence.every((token, i) => haystack[start + i] === token));
}

export interface IDropdownAttrs extends ComponentAttrs {
  /** A class name to apply to the dropdown toggle button. */
  buttonClassName?: string;
  /** Additional attributes to apply to the dropdown toggle button. */
  buttonAttrs?: Record<string, string>;
  /** A class name to apply to the dropdown menu. */
  menuClassName?: string;
  /** The name of an icon to show in the dropdown toggle button. */
  icon?: string;
  /**
   * Keep the toggle icon's declared style even when the forum forces a Font
   * Awesome style, for an icon whose meaning depends on its style.
   */
  noStyleOverride?: boolean;
  /** The name of an icon to show on the right of the button. */
  caretIcon?: string;
  /** The label of the dropdown toggle button. Defaults to 'Controls'. */
  label: Mithril.Children;
  /** The helper text to display under the button label. */
  helperText: Mithril.Children;
  /** The label used to describe the dropdown toggle button to assistive readers. Defaults to 'Toggle dropdown menu'. */
  accessibleToggleLabel?: string;
  /** An optional tooltip to show when hovering over the dropdown toggle button. */
  tooltip?: string;
  /** An action to take when the dropdown is collapsed. */
  onhide?: () => void;
  /** An action to take when the dropdown is opened. */
  onshow?: () => void;

  lazyDraw?: boolean;
}

/**
 * The `Dropdown` component displays a button which, when clicked, shows a
 * dropdown menu beneath it.
 *
 * The children will be displayed as a list inside the dropdown menu.
 */
export default class Dropdown<CustomAttrs extends IDropdownAttrs = IDropdownAttrs> extends Component<CustomAttrs> {
  protected showing = false;
  protected closeWatcher?: CloseWatcher;

  static initAttrs(attrs: IDropdownAttrs) {
    attrs.className ||= '';
    attrs.buttonClassName ||= '';
    attrs.menuClassName ||= '';
    attrs.label ||= '';
    attrs.caretIcon ??= 'fas fa-caret-down';
    attrs.accessibleToggleLabel ||= extractText(app.translator.trans('core.lib.dropdown.toggle_dropdown_accessible_label'));
  }

  view(vnode: Mithril.Vnode<CustomAttrs, this>) {
    const items = vnode.children ? listItems(vnode.children as ModdedChildrenWithItemName[]) : [];
    const renderItems = this.attrs.lazyDraw ? this.showing : true;

    return (
      <div className={'ButtonGroup Dropdown dropdown ' + this.attrs.className + ' itemCount' + items.length + (this.showing ? ' open' : '')}>
        {this.renderButton(vnode.children as Mithril.ChildArray)}
        {renderItems && this.getMenu(items)}
      </div>
    );
  }

  protected renderButton(children: Mithril.ChildArray): Mithril.Vnode<any, any> {
    return this.wrapButton(this.getButton(children));
  }

  protected wrapButton(button: Mithril.Vnode<any, any>): Mithril.Vnode<any, any> {
    const tooltip = this.getButtonTooltip(button);

    if (!tooltip) return button;

    return (
      <Tooltip position="bottom" {...tooltip} tooltipVisible={this.showing ? false : undefined}>
        {button}
      </Tooltip>
    );
  }

  protected getButtonTooltip(button: Mithril.Vnode<any, any>): TooltipAttrs | undefined {
    const { tooltip } = this.attrs;

    if (!tooltip) return;

    return { text: tooltip, ariaLabel: this.getButtonAriaLabel(button) };
  }

  /**
   * The toggle's own accessible name, if it has one.
   *
   * `Button` accepts translation arrays for `aria-label`, so flatten it the
   * way `Button` does: an array passed straight to `setAttribute` would be
   * comma-joined, and an empty one would wipe the name.
   */
  protected getButtonAriaLabel(button: Mithril.Vnode<any, any>): string | undefined {
    return extractText(button.attrs['aria-label']).trim() || undefined;
  }

  oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.oncreate(vnode);

    // When opening the dropdown menu, work out if the menu goes beyond the
    // bottom of the viewport. If it does, we will apply class to make it show
    // above the toggle button instead of below it.
    this.$().on('shown.bs.dropdown', () => {
      const { lazyDraw, onshow } = this.attrs;

      this.showing = true;

      // If using lazy drawing, redraw before calling `onshow` function
      // to make sure the menu DOM exists in case the callback tries to use it.
      if (lazyDraw) {
        m.redraw.sync();
      }

      if (typeof onshow === 'function') {
        onshow();
      }

      // If not using lazy drawing, keep previous functionality
      // of redrawing after calling onshow()
      if (!lazyDraw) {
        m.redraw();
      }

      const $menu = this.$('.Dropdown-menu');
      const isRight = $menu.hasClass('Dropdown-menu--right');

      $menu.removeClass('Dropdown-menu--top Dropdown-menu--right');

      const top = $menu.offset()?.top ?? 0;
      const height = $menu.height() ?? 0;
      const windowScrollTop = $(window).scrollTop() ?? 0;
      const windowHeight = $(window).height() ?? 0;

      $menu.toggleClass('Dropdown-menu--top', top + height > windowScrollTop + windowHeight);

      if (($menu.offset()?.top || 0) < 0) {
        $menu.removeClass('Dropdown-menu--top');
      }

      const left = $menu.offset()?.left ?? 0;
      const width = $menu.width() ?? 0;
      const windowScrollLeft = $(window).scrollLeft() ?? 0;
      const windowWidth = $(window).width() ?? 0;

      const isRtl = $menu.css('direction') === 'rtl';
      const overflows = isRtl ? left < windowScrollLeft : left + width > windowScrollLeft + windowWidth;

      $menu.toggleClass('Dropdown-menu--right', isRight || overflows);

      if ('CloseWatcher' in window) {
        this.closeWatcher?.destroy();
        this.closeWatcher = new CloseWatcher();
        this.closeWatcher.onclose = () => {
          // @ts-ignore - missing dropdown types
          this.$('.Dropdown-toggle').dropdown('toggle');
        };
      }
    });

    this.$().on('hidden.bs.dropdown', () => {
      this.showing = false;
      this.closeWatcher?.destroy();
      this.closeWatcher = undefined;

      if (this.attrs.onhide) {
        this.attrs.onhide();
      }

      m.redraw();
    });

    // Safari fix: Only close on focusout if relatedTarget exists and is outside.
    // In Safari, clicks on menu items trigger focusout with relatedTarget=null,
    // which was causing premature dropdown closure. Bootstrap handles click-outside,
    // so we only need to handle keyboard navigation (tab) away from the dropdown.
    this.$().on('focusout', (e: JQuery.FocusOutEvent) => {
      // If relatedTarget is null, it's likely a click event - let Bootstrap handle it
      if (!e.relatedTarget) {
        return;
      }

      // Check if the new focused element is outside of this dropdown
      if (!this.$().has(e.relatedTarget as Element).length) {
        this.$().trigger('hidden.bs.dropdown');
      }
    });
  }

  /**
   * Get the template for the button.
   */
  getButton(children: Mithril.ChildArray): Mithril.Vnode<any, any> {
    return (
      <button
        type="button"
        className={'Dropdown-toggle ' + this.attrs.buttonClassName}
        aria-haspopup="menu"
        aria-label={this.getAccessibleLabel(children)}
        data-toggle="dropdown"
        onclick={this.attrs.onclick}
        {...this.attrs.buttonAttrs}
      >
        {this.getButtonContent(children)}
      </button>
    );
  }

  /**
   * The text shown in the toggle button, as plain text.
   */
  getVisibleLabel(children: Mithril.ChildArray): string {
    return extractText(this.attrs.label).trim();
  }

  /**
   * The accessible name of the toggle button.
   *
   * It starts with the visible label, so that the name contains the text the
   * button displays (WCAG 2.5.3, Label in Name), followed by the description of
   * what the button does. Speech-input users can then activate the button by
   * saying what they see on it.
   */
  getAccessibleLabel(children: Mithril.ChildArray): string | undefined {
    // Callers pass `app.translator.trans()` results, which are arrays, not strings.
    const description = this.attrs.accessibleToggleLabel ? extractText(this.attrs.accessibleToggleLabel).trim() : undefined;
    const visible = this.getVisibleLabel(children);

    if (!visible) return description;
    if (!description || containsTokens(description, visible)) return description || visible;

    return `${visible}, ${description}`;
  }

  /**
   * Get the template for the button's content.
   */
  getButtonContent(children: Mithril.ChildArray): Mithril.ChildArray {
    return [
      this.attrs.icon ? <Icon name={this.attrs.icon} noStyleOverride={this.attrs.noStyleOverride} className="Button-icon" /> : '',
      <span className="Button-label">
        <span className="Button-labelText">{this.attrs.label}</span>
        {this.getButtonSubContent()}
      </span>,
      this.attrs.caretIcon ? <Icon name={this.attrs.caretIcon} className="Button-caret" /> : '',
    ];
  }

  protected getButtonSubContent(): Mithril.Children {
    return this.attrs.helperText ? <span className="Button-helperText">{this.attrs.helperText}</span> : null;
  }

  getMenu(items: Mithril.Vnode<any, any>[]): Mithril.Vnode<any, any> {
    return <ul className={'Dropdown-menu dropdown-menu ' + this.attrs.menuClassName}>{items}</ul>;
  }
}
