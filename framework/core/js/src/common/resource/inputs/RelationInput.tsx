import app from '../../app';
import Component, { type ComponentAttrs } from '../../Component';
import Button from '../../components/Button';
import Icon from '../../components/Icon';
import LoadingIndicator from '../../components/LoadingIndicator';
import Switch from '../../components/Switch';
import RequestError from '../../utils/RequestError';
import type Model from '../../Model';
import type Stream from '../../utils/Stream';
import type Mithril from 'mithril';
import { relatedRecordLabel } from '../resolvers';
import { isPaginatedType, isSearchableType } from '../descriptor';

export interface RelationOption {
  value: string;
  label: string;
  disabled?: boolean;
}

/** What `RelationInput.loadPage()` loads into. */
export interface RelationPages {
  items: Model[];
  hasMore: boolean;
  isLoading: boolean;
  loaded: boolean;
  /**
   * The last load failed. `loadItems()`, `loadMore()` and a newly typed search clear it; `retry()` leaves it
   * true while it loads, so that its button stays.
   */
  failed: boolean;
}

export interface RelationInputAttrs extends ComponentAttrs {
  type: string;
  multiple: boolean;
  /** The attribute shown as the option label; `relatedRecordLabel()` falls back from it. */
  display?: string;
  stream: Stream<Model | Model[] | null>;
  name?: string;
  placeholder?: string;
  /** Offer an empty choice on single pickers. */
  nullable?: boolean;
  disabled?: boolean;
  /** Show the search box, which sends `filter[q]`. Default `isSearchableType(type)`. */
  search?: boolean;
  /** Rows per request. Default 20. */
  pageSize?: number;
}

/**
 * An async picker for related records: a select for single relations, a list of switches for multiple
 * ones. The current selection is always offered, loaded or not.
 */
export default class RelationInput<Attrs extends RelationInputAttrs = RelationInputAttrs> extends Component<Attrs> {
  static SEARCH_DELAY = 250;
  static PAGE_SIZE = 20;

  isLoading: boolean = false;
  loaded: boolean = false;
  failed: boolean = false;
  items: Model[] = [];
  hasMore: boolean = false;
  query: string = '';

  protected searchTimeout: ReturnType<typeof setTimeout> | null = null;
  protected requestCount: number = 0;

  oninit(vnode: Mithril.Vnode<Attrs, this>) {
    super.oninit(vnode);

    if (this.attrs.multiple) {
      this.loadItems();
    }
  }

  onremove(vnode: Mithril.VnodeDOM<Attrs, this>) {
    super.onremove(vnode);

    if (this.searchTimeout) clearTimeout(this.searchTimeout);
  }

  view(): Mithril.Children {
    return (
      <div className="ResourceRelationInput">
        {this.searchable() && (
          <input
            className="FormControl ResourceRelationInput-search"
            type="search"
            value={this.query}
            placeholder={app.translator.trans('core.lib.search.placeholder', {}, true)}
            aria-label={app.translator.trans('core.lib.search.placeholder', {}, true)}
            disabled={this.attrs.disabled}
            oninput={(event: InputEvent) => this.search((event.target as HTMLInputElement).value)}
            onkeydown={(event: KeyboardEvent) => this.onsearchkeydown(event)}
          />
        )}
        {this.attrs.multiple ? this.multipleView() : this.singleView()}
        {this.footerView()}
      </div>
    );
  }

  searchable(): boolean {
    return this.attrs.search ?? isSearchableType(this.attrs.type);
  }

  singleView(): Mithril.Children {
    const selected = this.selected()[0] ?? null;
    const value = selected ? selected.id() : '';

    // `Select`'s options object would put integer-like ids first and lose the API's order.
    return (
      <span className="Select">
        <select
          className="Select-input FormControl"
          name={this.attrs.name}
          value={value}
          disabled={this.attrs.disabled}
          onchange={(event: Event) => this.select((event.target as HTMLSelectElement).value)}
          onfocus={() => this.loaded || this.isLoading || this.loadItems()}
        >
          {this.options().map((option) => (
            <option value={option.value} selected={option.value === value} disabled={option.disabled}>
              {option.label}
            </option>
          ))}
        </select>
        <Icon name="fas fa-sort" className="Select-caret" />
      </span>
    );
  }

  multipleView(): Mithril.Children {
    const selectedIds = this.selected().map((item) => item.id());

    return (
      <div className="ResourceRelationInput-list">
        {this.candidates().map((item) => (
          <div key={item.id()} className="ResourceRelationInput-item">
            <Switch state={selectedIds.includes(item.id())} disabled={this.attrs.disabled} onchange={() => this.toggle(item)}>
              {this.itemLabel(item)}
            </Switch>
          </div>
        ))}
      </div>
    );
  }

  footerView(): Mithril.Children {
    if (this.failed) return this.errorView();
    if (this.hasMore) return this.moreButton();
    if (this.attrs.multiple && this.isLoading) return <LoadingIndicator display="inline" size="small" />;

    return null;
  }

  moreButton(): Mithril.Children {
    return (
      <Button
        className="Button Button--link ResourceRelationInput-more"
        loading={this.isLoading}
        disabled={this.attrs.disabled}
        onclick={(event: MouseEvent) => this.loadFromButton(event, this.loadMore())}
      >
        {app.translator.trans('core.lib.resource.relation.load_more')}
      </Button>
    );
  }

  errorView(): Mithril.Children {
    return (
      <div className="ResourceRelationInput-error" role="alert">
        <span>{app.translator.trans('core.lib.resource.relation.load_error')}</span>
        <Button
          className="Button Button--link ResourceRelationInput-retry"
          loading={this.isLoading}
          disabled={this.attrs.disabled}
          onclick={(event: MouseEvent) => this.loadFromButton(event, this.retry())}
        >
          {app.translator.trans('core.lib.resource.relation.retry_button')}
        </Button>
      </div>
    );
  }

  itemLabel(item: Model): string {
    return relatedRecordLabel(item, this.attrs.display);
  }

  selected(): Model[] {
    const value = this.attrs.stream();

    if (Array.isArray(value)) return value;

    return value ? [value] : [];
  }

  candidates(): Model[] {
    const ids = new Set(this.items.map((item) => item.id()));

    return [...this.selected().filter((item) => !ids.has(item.id())), ...this.items];
  }

  /** Enter would submit the form the picker sits in. */
  onsearchkeydown(event: KeyboardEvent) {
    if (event.key !== 'Enter') return;

    event.preventDefault();

    this.loadItems();
  }

  options(): RelationOption[] {
    const options: RelationOption[] = [];

    if (this.attrs.nullable || !this.selected().length) {
      options.push({ value: '', label: this.attrs.placeholder ?? '' });
    }

    this.candidates().forEach((item) => options.push({ value: item.id()!, label: this.itemLabel(item) }));

    if (this.isLoading) {
      options.push({ value: 'loading', label: app.translator.trans('core.lib.loading_indicator.accessible_label', {}, true), disabled: true });
    }

    return options;
  }

  select(id: string) {
    this.attrs.stream(this.candidates().find((item) => item.id() === id) ?? null);
  }

  toggle(item: Model) {
    const current = this.selected();

    this.attrs.stream(
      current.some((selected) => selected.id() === item.id()) ? current.filter((selected) => selected.id() !== item.id()) : [...current, item]
    );
  }

  search(query: string) {
    this.query = query;
    // The loaded rows belong to the previous query; "Load more" would append at their offset.
    this.hasMore = false;
    this.failed = false;

    // Drop any response still in flight for the previous query.
    this.requestCount++;
    this.isLoading = false;

    if (this.searchTimeout) clearTimeout(this.searchTimeout);

    this.searchTimeout = setTimeout(() => this.loadItems(), RelationInput.SEARCH_DELAY);
  }

  fetchPage(offset: number): Promise<{ items: Model[]; hasMore: boolean }> {
    return RelationInput.fetchPage(this.attrs.type, { offset, limit: this.attrs.pageSize ?? RelationInput.PAGE_SIZE, query: this.query });
  }

  /** An unpaginated type is requested without page parameters, so it comes back whole. */
  static async fetchPage(
    type: string,
    { offset, limit, query = '' }: { offset: number; limit: number; query?: string }
  ): Promise<{ items: Model[]; hasMore: boolean }> {
    const paginated = await isPaginatedType(type);
    const params: Record<string, unknown> = paginated ? { page: { offset, limit } } : {};

    if (query) params.filter = { q: query };

    const results = await app.store.find<Model[]>(type, params);

    return { items: [...results], hasMore: paginated && !!results.payload?.links?.next };
  }

  /** The first page for the current query, replacing what was loaded. */
  loadItems(): Promise<void> {
    this.failed = false;

    return this.load(false);
  }

  loadMore(): Promise<void> {
    this.failed = false;

    return this.load(true);
  }

  /** After a failure: the next page after a failed "Load more", else the first. */
  retry(): Promise<void> {
    return this.load(this.loaded);
  }

  /** Keeps the keyboard focus when the load removes the pressed button: on the first option it brought, else on "Retry" or the last control. */
  protected loadFromButton(event: MouseEvent, load: Promise<void>): Promise<void> {
    const known = this.loaded ? this.items.length : 0;

    return RelationInput.keepFocus(event.currentTarget as HTMLElement, load, () => {
      const options = this.element.querySelectorAll<HTMLElement>('.ResourceRelationInput-item input');
      const controls = this.element.querySelectorAll<HTMLElement>('input, select, .ResourceRelationInput-retry');

      return options[options.length - (this.items.length - known)] ?? controls[controls.length - 1];
    });
  }

  protected load(append: boolean): Promise<void> {
    if (!append && this.searchTimeout) clearTimeout(this.searchTimeout);

    const request = ++this.requestCount;

    return RelationInput.loadPage(
      this,
      append,
      (offset) => this.fetchPage(offset),
      () => request === this.requestCount
    );
  }

  /**
   * Loads the first page into `pages`, or appends the next. Only the latest request may land: a slow
   * earlier response must not overwrite newer results. `app.store.find()` already alerted a failed
   * request; any other error of `fetchPage()` is printed to the console. A failure sets `failed` and a
   * success clears it; while loading it stays as the caller set it. A failed first page clears `loaded`,
   * so whatever loads on demand asks again.
   */
  static async loadPage(
    pages: RelationPages,
    append: boolean,
    fetchPage: (offset: number) => Promise<{ items: Model[]; hasMore: boolean }>,
    isLatest: () => boolean
  ): Promise<void> {
    pages.isLoading = true;
    m.redraw();

    let page: Awaited<ReturnType<typeof fetchPage>>;

    try {
      page = await fetchPage(append ? pages.items.length : 0);
    } catch (error) {
      if (!(error instanceof RequestError)) console.error('RelationInput.loadPage():', error);

      if (isLatest()) {
        pages.failed = true;
        if (!append) pages.loaded = false;
        pages.isLoading = false;
        m.redraw();
      }

      return;
    }

    if (!isLatest()) return;

    // Before the merge, so that the loading state also ends when the page can't be read.
    pages.isLoading = false;
    m.redraw();

    const known = new Set(append ? pages.items.map((item) => item.id()) : []);
    pages.items = append ? [...pages.items, ...page.items.filter((item) => !known.has(item.id()))] : page.items;
    pages.hasMore = page.hasMore;
    pages.loaded = true;
    pages.failed = false;
  }

  /** Focuses `next()` when the focused `button` is gone from the page once `load` has settled. */
  static async keepFocus(button: HTMLElement, load: Promise<void>, next: () => HTMLElement | undefined): Promise<void> {
    await load;

    if (document.activeElement !== button) return;

    m.redraw.sync();

    if (!button.isConnected) next()?.focus();
  }
}
