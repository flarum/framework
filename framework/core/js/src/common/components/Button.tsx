import type Mithril from 'mithril';
import Component, { ComponentAttrs } from '../Component';
import fireDebugWarning from '../helpers/fireDebugWarning';
import classList from '../utils/classList';
import extractText from '../utils/extractText';
import LoadingIndicator from './LoadingIndicator';
import Icon from './Icon';

export interface IButtonAttrs extends ComponentAttrs {
  /**
   * Class(es) of an optional icon to be rendered within the button.
   *
   * If provided, the button will gain a `has-icon` class.
   *
   * You may also provide a rendered icon element directly.
   */
  icon?: string | boolean | Mithril.Children;
  /**
   * Keep the icon's declared style even when the forum forces a Font Awesome
   * style, for an icon whose meaning depends on its style. Forwarded to the
   * icon this button renders.
   */
  noStyleOverride?: boolean;
  /**
   * Disables button from user input.
   *
   * Default: `false`
   */
  disabled?: boolean;
  /**
   * Show a loading spinner within the button.
   *
   * If `true`, the button also does nothing when clicked. It can still take focus.
   *
   * Default: `false`
   */
  loading?: boolean;
  /**
   * Accessible text for the button. This should always be present if the button only
   * contains an icon.
   *
   * The textual content of this attribute is passed to the DOM element as `aria-label`.
   */
  'aria-label'?: string | Mithril.ChildArray;
  /**
   * Button type.
   *
   * Default: `"button"`
   *
   * @see https://developer.mozilla.org/en-US/docs/Web/HTML/Element/button#attr-type
   */
  type?: string;
  /**
   * Helper text. Displayed under the button label.
   *
   * Default: `null`
   */
  helperText?: Mithril.Children;
}

/**
 * The `Button` component defines an element which, when clicked, performs an
 * action.
 *
 * Other attrs will be assigned as attributes on the `<button>` element.
 *
 * Note that a Button has no default class names. This is because a Button can
 * be used to represent any generic clickable control, like a menu item. Common
 * styles can be applied by providing `className="Button"` to the Button component.
 */
export default class Button<CustomAttrs extends IButtonAttrs = IButtonAttrs> extends Component<CustomAttrs> {
  view(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    let {
      type,
      'aria-label': ariaLabel,
      icon: iconName,
      noStyleOverride,
      disabled,
      loading,
      className,
      class: _class,
      helperText,
      ...attrs
    } = this.attrs;

    // If no `type` attr provided, set to "button"
    type ||= 'button';

    // If given a translation object, extract the text.
    if (typeof ariaLabel === 'object') {
      ariaLabel = extractText(ariaLabel);
    }

    if (disabled || loading) {
      delete attrs.onclick;
    }

    className = classList(_class, className, {
      hasIcon: iconName,
      disabled: disabled || loading,
      loading: loading,
      hasSubContent: !!this.getButtonSubContent(),
    });

    const buttonAttrs = {
      disabled,
      className,
      type,
      'aria-label': ariaLabel,
      ...attrs,
      // Not the `disabled` attribute, which would take the focus away from the button.
      ...(loading && type !== 'button' && { onclick: (e: MouseEvent) => e.preventDefault() }),
    };

    return <button {...buttonAttrs}>{this.getButtonContent(vnode.children)}</button>;
  }

  oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.oncreate(vnode);

    const { 'aria-label': ariaLabel } = this.attrs;

    if (
      this.view === Button.prototype.view &&
      !ariaLabel &&
      !extractText(vnode.children) &&
      !this.element?.getAttribute?.('aria-label') &&
      !this.element?.getAttribute?.('aria-labelledby')
    ) {
      fireDebugWarning(
        '[Flarum Accessibility Warning] Button has no content and no accessible label. This means that screen-readers will not be able to interpret its meaning and just read "Button". Consider providing accessible text via the `aria-label` or `aria-labelledby` attribute. https://web.dev/button-name',
        this.element
      );
    }
  }

  /**
   * Get the template for the button's content.
   */
  protected getButtonContent(children: Mithril.Children): Mithril.ChildArray {
    const icon = this.attrs.icon;

    return [
      icon &&
        (typeof icon === 'string' || icon === true ? (
          <Icon name={icon} noStyleOverride={this.attrs.noStyleOverride} className="Button-icon" />
        ) : (
          icon
        )),
      children && (
        <span className="Button-label">
          <span className="Button-labelText">{children}</span>
          {this.getButtonSubContent()}
        </span>
      ),
      this.attrs.loading && <LoadingIndicator size="small" display="inline" />,
    ];
  }

  protected getButtonSubContent(): Mithril.Children {
    return this.attrs.helperText ? <span className="Button-helperText">{this.attrs.helperText}</span> : null;
  }
}
