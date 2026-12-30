import Button from './Button';
import Link from './Link';
import classList from '../utils/classList';
import encodeRouteColons from '../utils/encodeRouteColons';

/**
 * The `LinkButton` component defines a `Button` which links to a route.
 *
 * ### Attrs
 *
 * All of the attrs accepted by `Button`, plus:
 *
 * - `active` Whether or not the page that this button links to is currently
 *   active.
 * - `href` The URL to link to. If the current URL `m.route()` matches this,
 *   the `active` prop will automatically be set to true.
 * - `force` Whether the page should be fully rerendered. Defaults to `true`.
 */
export default class LinkButton extends Button {
  static initAttrs(attrs) {
    super.initAttrs(attrs);

    attrs.active = this.isActive(attrs);
    attrs.className = classList('LinkButton', attrs.className);
    if (attrs.force === undefined) attrs.force = true;
  }

  view(vnode) {
    const vdom = super.view(vnode);

    vdom.tag = Link;
    vdom.attrs.active = String(vdom.attrs.active);
    delete vdom.attrs.type;

    return vdom;
  }

  /**
   * Determine whether a component with the given attrs is 'active'.
   *
   * @param {object} attrs
   * @return {boolean}
   */
  static isActive(attrs) {
    if (typeof attrs.active !== 'undefined') return attrs.active;

    // Older links may have literal colons in their path parameters.
    const path = (url) => (url == null ? undefined : encodeRouteColons(url.split('?', 1)[0]));

    return path(m.route.get()) === path(attrs.href);
  }
}
