import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';
import LoadError from './LoadError';

type Loader<Attrs extends ComponentAttrs> = () => Promise<{ default: new () => Component<Attrs, any> }>;

export interface LazyComponentAttrs extends ComponentAttrs {
  /** The same function on every redraw: what it loaded is remembered by it. */
  load: Loader<any>;
  componentAttrs: ComponentAttrs;
}

export default class LazyComponent extends Component<LazyComponentAttrs> {
  protected static loaded = new Map<Loader<any>, new () => Component<any, any>>();

  protected failed = false;
  protected failures = 0;
  protected retry: ReturnType<typeof setTimeout> | null = null;
  protected removed = false;

  static of<Attrs extends ComponentAttrs>(load: Loader<Attrs>, attrs: Attrs): Mithril.Children {
    return <LazyComponent load={load} componentAttrs={attrs} />;
  }

  static isLoaded(load: Loader<any>): boolean {
    return this.loaded.has(load);
  }

  static async fetch(load: Loader<any>): Promise<void> {
    if (!this.loaded.has(load)) this.loaded.set(load, (await load()).default);
  }

  oninit(vnode: Mithril.Vnode<LazyComponentAttrs, this>) {
    super.oninit(vnode);
    this.load();
  }

  onbeforeupdate(vnode: Mithril.VnodeDOM<LazyComponentAttrs, this>) {
    const previous = this.attrs.load;

    super.onbeforeupdate(vnode);

    if (this.attrs.load !== previous) {
      this.failures = 0;
      this.load();
    }
  }

  onremove(vnode: Mithril.VnodeDOM<LazyComponentAttrs, this>) {
    super.onremove(vnode);
    this.removed = true;
    this.stopRetrying();
  }

  view() {
    const Loaded = LazyComponent.loaded.get(this.attrs.load);

    if (Loaded) return <Loaded {...this.attrs.componentAttrs} />;

    if (this.failed) return <LoadError message={app.translator.trans('core.lib.error.generic_message')} onretry={() => this.load()} />;

    return <LoadingIndicator />;
  }

  protected load() {
    this.failed = false;
    this.request();
  }

  protected request() {
    const { load } = this.attrs;

    this.stopRetrying();

    if (LazyComponent.isLoaded(load)) return;

    LazyComponent.fetch(load)
      .catch((error) => {
        console.error(error);

        if (this.removed || load !== this.attrs.load) return;

        this.failed = true;
        // A run that is going may need its panel to move it along, with nobody there to press "Try again".
        this.retry = setTimeout(() => this.request(), Math.min(2000 * 2 ** this.failures++, 30000));
      })
      .then(() => m.redraw());
  }

  protected stopRetrying() {
    if (this.retry !== null) clearTimeout(this.retry);
    this.retry = null;
  }
}
