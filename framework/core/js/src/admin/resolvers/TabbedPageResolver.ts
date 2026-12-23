import DefaultResolver from '../../common/resolvers/DefaultResolver';
import type Component from '../../common/Component';
import type { ComponentAttrs } from '../../common/Component';

export default class TabbedPageResolver<
  Attrs extends ComponentAttrs,
  Comp extends Component<Attrs & { routeName: string }>,
  RouteArgs extends Record<string, unknown> = {},
> extends DefaultResolver<Attrs, Comp, RouteArgs> {
  protected forcedKey?: unknown;

  /**
   * Switching tabs (`?tab=`) keeps the page, and any unsaved changes on it.
   *
   * A forced link, such as one in the sidebar, adds a `key` to the params through the
   * history state. Links between tabs don't carry it, so the last one stays in use.
   */
  makeKey(): string {
    const { tab, key = this.forcedKey, ...params } = m.route.param() as Record<string, unknown>;

    this.forcedKey = key;

    return this.routeName + JSON.stringify({ ...params, key });
  }
}
