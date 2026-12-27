import PaginatedListState, { type PaginatedListRequestParams } from '../states/PaginatedListState';
import type Model from '../Model';
import type { ApiQueryParamsPlural } from '../Store';
import ItemList from '../utils/ItemList';
import type ResourceDefinition from './ResourceDefinition';
import type { Filter, ResourceDescriptor } from './types';
import ViewPreferences, { type SavedView } from './ViewPreferences';

export interface ResourceListParams {
  sort?: string;
  q?: string;
  filter?: Record<string, string>;
}

export interface ResourceListOptions {
  /** Keep the sort, search, filters and page in the URL query. Default true. */
  syncUrl?: boolean;
  /** Save the filters and sort per type and open with them. Default `syncUrl`. */
  persist?: boolean;
  pageSize?: number;
}

/** Hash routes (admin) have their query string after the hash. */
export function readQuery(): URLSearchParams {
  const hash = window.location.hash;

  return new URLSearchParams(hash.startsWith('#/') ? (hash.split('?', 2)[1] ?? '') : window.location.search);
}

export function writeQuery(params: URLSearchParams): void {
  const query = params.toString();
  const { pathname, search, hash } = window.location;

  if (hash.startsWith('#/')) {
    const path = hash.split('?', 2)[0];
    window.history.replaceState(window.history.state, '', `${pathname}${search}${path}${query ? '?' + query : ''}`);
  } else {
    window.history.replaceState(window.history.state, '', `${pathname}${query ? '?' + query : ''}${hash}`);
  }
}

export interface ResourceSelection {
  ids: Set<string>;
}

const FILTER_PARAM = /^filter\[(.+)\]$/;

/** A list of one resource type. It opens with the URL's filters and sort, else with the saved view. */
export default class ResourceListState<M extends Model = Model> extends PaginatedListState<M, ResourceListParams> {
  public readonly definition: ResourceDefinition<M>;
  protected syncUrl: boolean;
  protected persist: boolean;

  protected filterItems: ItemList<Filter> | null = null;
  protected filtersDescriptor: ResourceDescriptor | null = null;

  /** Any page, sort, filter or search change clears it. */
  public selection: ResourceSelection = { ids: new Set() };

  constructor(definition: ResourceDefinition<M>, options: ResourceListOptions = {}) {
    super({}, 1, options.pageSize ?? PaginatedListState.DEFAULT_PAGE_SIZE);

    this.definition = definition;
    this.syncUrl = options.syncUrl ?? true;
    this.persist = options.persist ?? this.syncUrl;
  }

  get type(): string {
    return this.definition.type;
  }

  async load(): Promise<void> {
    await this.definition.load();

    const query = this.syncUrl ? readQuery() : new URLSearchParams();
    const url = this.urlView(query);
    const saved = this.savedView();
    const view = url ?? saved ?? {};
    const defaults = this.defaultView();
    const filter = { ...view.filter };
    const page = Math.max(1, parseInt(query.get('page') ?? '1', 10) || 1);

    Object.entries(defaults.filter ?? {}).forEach(([key, value]) => {
      if (!(key in (url?.filter ?? {})) && !(key in (saved?.filter ?? {}))) filter[key] = value;
    });

    const sort = view.sort || defaults.sort;

    this.params = this.clean({
      sort: sort && this.isSortable(sort) ? sort : '',
      q: query.get('q') ?? '',
      filter: this.withRequired(filter),
    });

    await this.refresh(page);
  }

  /** Null when the URL names neither a filter nor a sort. */
  urlView(query: URLSearchParams): SavedView | null {
    const filters = this.filterKeys();
    const filter: Record<string, string> = {};
    let explicit = query.has('sort');

    query.forEach((value, key) => {
      const match = key.match(FILTER_PARAM);

      if (!match) return;

      explicit = true;

      if (filters.includes(match[1])) {
        const offered = this.offeredValue(match[1], value);

        if (offered !== undefined) filter[match[1]] ??= offered;
      } else if (match[1].startsWith('-') && this.isNegatable(match[1].slice(1))) {
        const negated = match[1].slice(1);
        const offered = this.offeredValue(negated, value === '1' ? '0' : '');

        if (offered !== undefined) filter[negated] = offered;
      }
    });

    return explicit ? { sort: query.get('sort') ?? '', filter } : null;
  }

  savedView(): SavedView | null {
    const saved = this.persist ? ViewPreferences.load(this.type) : null;

    if (!saved) return null;

    const filters = this.filterKeys();
    const filter: Record<string, string> = {};

    Object.entries(saved.filter ?? {}).forEach(([key, value]) => {
      if (!filters.includes(key)) return;

      const offered = this.offeredValue(key, value);

      if (offered !== undefined) filter[key] = offered;
    });

    return { sort: saved.sort, filter };
  }

  /** Drops the enum values the descriptor does not offer; undefined when none is left. */
  protected offeredValue(key: string, value: string): string | undefined {
    const allowed = this.definition.descriptor?.filters?.find((described) => described.key === key)?.enum;

    if (!allowed || value === '') return value;

    return (
      value
        .split(',')
        .filter((part) => allowed.includes(part))
        .join(',') || undefined
    );
  }

  /** A subclass may add a default `sort`. */
  defaultView(): SavedView {
    const filter: Record<string, string> = {};

    Object.entries(this.filters().toObject()).forEach(([key, item]) => {
      if (item.content.default) filter[key] = item.content.default;
    });

    return { filter };
  }

  /** `''` marks a cleared filter, so that its default does not come back. */
  protected withClearedDefaults(filter: Record<string, string> = {}): Record<string, string> {
    const out = { ...filter };

    Object.entries(this.filters().toObject()).forEach(([key, item]) => {
      if (item.content.default && !out[key]) out[key] = '';
    });

    return out;
  }

  isRequired(key: string): boolean {
    const filters = this.filters();

    return filters.has(key) && !!filters.get(key).required;
  }

  /** An empty required filter keeps its previous value, else takes the saved or the default one. */
  protected withRequired(filter: Record<string, string>, previous: Record<string, string> = {}): Record<string, string> {
    const out = { ...filter };
    let saved: SavedView | null | undefined;

    Object.entries(this.filters().toObject()).forEach(([key, item]) => {
      if (!item.content.required || (out[key] ?? '') !== '') return;

      if (previous[key]) {
        out[key] = previous[key];
        return;
      }

      saved ??= this.savedView();
      out[key] = saved?.filter?.[key] || item.content.default || '';
    });

    return out;
  }

  sorts(): string[] {
    return this.definition.descriptor?.sorts ?? [];
  }

  filterKeys(): string[] {
    return Object.keys(this.filters().toObject());
  }

  /** Whether "No" (`'0'`) is sent as `filter[-key]=1`. */
  isNegatable(key: string): boolean {
    const filters = this.filters();

    return filters.has(key) && !!filters.get(key).negatable;
  }

  /** Built once per descriptor. */
  filters(): ItemList<Filter> {
    const descriptor = this.definition.descriptor;

    if (descriptor && descriptor !== this.filtersDescriptor) {
      this.filterItems = this.definition.filters();
      this.filtersDescriptor = descriptor;
    }

    return this.filterItems ?? new ItemList<Filter>();
  }

  /** The `filter[…]` key and value in the request and the URL. */
  filterParam(key: string, value: string): [string, string] {
    return value === '0' && this.isNegatable(key) ? [`-${key}`, '1'] : [key, value];
  }

  /** Required filters and the search stay. */
  clearFilters(): Promise<void> {
    return this.update({ ...this.params, filter: {} });
  }

  isSortable(sort: string): boolean {
    return sort !== '' && this.sorts().includes(sort.replace(/^-/, ''));
  }

  /** `name`, `-name` or `''` for the default; unknown sorts are ignored. */
  setSort(sort: string): Promise<void> {
    if (sort !== '' && !this.isSortable(sort)) return Promise.resolve();

    return this.update({ ...this.params, sort });
  }

  setQuery(query: string): Promise<void> {
    return this.update({ ...this.params, q: query });
  }

  setFilter(key: string, value: string | null | undefined): Promise<void> {
    return this.update({ ...this.params, filter: { ...this.params.filter, [key]: value ?? '' } });
  }

  changeSort(sort: string) {
    this.setSort(sort);
  }

  changeFilter(key: string, value: any) {
    this.setFilter(key, value);
  }

  getQuery(): string {
    return this.params.q ?? '';
  }

  getFilter(key: string): string {
    return this.params.filter?.[key] ?? '';
  }

  /** True until the descriptor is loaded. */
  isPaginated(): boolean {
    const descriptor = this.definition.descriptor;

    return !descriptor || !!descriptor.pagination;
  }

  public refresh(page: number = 1): Promise<void> {
    if (!this.pages.length) return super.refresh(page);

    return this.goto(page);
  }

  /** A page past the last one (a stale `?page=99`) goes to the last. */
  public goto(page: number): Promise<void> {
    if (!this.isPaginated()) page = 1;

    const generation = ++this.generation;

    this.loadingPrev = false;
    this.loadingNext = false;
    this.clearSelection();
    this.writeUrl(page);
    this.location = { page };

    if (!this.initialLoading) this.loadingPage = true;

    return this.errorShownByRequest(
      this.loadPage(page)
        .then((results) => {
          if (generation !== this.generation) return undefined;

          const last = this.pageCount();

          if (page > 1 && last !== null && page > last && !results.length) return this.goto(last);

          this.pages = [];
          this.parseResults(page, results);

          return undefined;
        })
        .finally(() => {
          if (generation !== this.generation) return;

          this.initialLoading = false;
          this.loadingPage = false;
        })
    );
  }

  /** Reload after records of this page were deleted, one page back when none are left. */
  public gotoAfterRemoval(removed: number = 1): Promise<void> {
    const page = this.currentPage();

    return this.goto(removed >= this.getItems().length && page > 1 ? page - 1 : page);
  }

  hasTotal(): boolean {
    return this.totalItems !== null;
  }

  pageCount(): number | null {
    if (this.totalItems === null) return null;

    return Math.max(1, Math.ceil(this.totalItems / (this.pageSize || PaginatedListState.DEFAULT_PAGE_SIZE)));
  }

  currentPage(): number {
    return this.location.page;
  }

  getItems(): M[] {
    return this.getAllItems();
  }

  isSelected(id: string): boolean {
    return this.selection.ids.has(id);
  }

  setSelected(id: string, selected: boolean): void {
    if (selected) this.selection.ids.add(id);
    else this.selection.ids.delete(id);
  }

  setPageSelected(selected: boolean, selectable: (model: M) => boolean = () => true): void {
    const models = selected ? this.getItems().filter(selectable) : [];

    this.selection = { ids: new Set(models.map((model) => model.id()!)) };
  }

  isPageSelected(selectable: (model: M) => boolean = () => true): boolean {
    const items = this.getItems().filter(selectable);

    return items.length > 0 && items.every((model) => this.isSelected(model.id()!));
  }

  clearSelection(): void {
    this.selection = { ids: new Set() };
  }

  selectedModels(): M[] {
    return this.getItems().filter((model) => this.isSelected(model.id()!));
  }

  /** The request parameters without the page. */
  listParams(): PaginatedListRequestParams {
    return this.requestParams();
  }

  /** Without page parameters the server sends an unpaginated type whole. */
  protected mutateRequestParams(params: ApiQueryParamsPlural, page: number): ApiQueryParamsPlural {
    const mutated = super.mutateRequestParams(params, page);

    if (!this.isPaginated()) delete mutated.page;

    return mutated;
  }

  protected requestParams(): PaginatedListRequestParams {
    const { filter: baseFilter, ...base } = this.definition.query() as PaginatedListRequestParams;
    const params: PaginatedListRequestParams = base;
    const filter: Record<string, unknown> = { ...(baseFilter as Record<string, unknown> | undefined) };

    if (this.params.q) filter.q = this.params.q;

    Object.entries(this.params.filter ?? {}).forEach(([key, value]) => {
      if (value === '') return;

      const [param, sent] = this.filterParam(key, value);
      filter[param] = sent;
    });

    if (this.params.sort && this.isSortable(this.params.sort)) params.sort = this.params.sort;
    if (Object.keys(filter).length) params.filter = filter;

    return params;
  }

  protected update(params: ResourceListParams): Promise<void> {
    const next = this.clean({ ...params, filter: this.withRequired(params.filter ?? {}, this.params.filter) });

    if (JSON.stringify(next) === JSON.stringify(this.params)) {
      return Promise.resolve();
    }

    this.params = next;

    if (this.persist) ViewPreferences.save(this.type, { sort: next.sort, filter: this.withClearedDefaults(next.filter) });

    return this.refresh(1);
  }

  /** Drops empty values. */
  protected clean(params: ResourceListParams): ResourceListParams {
    const out: ResourceListParams = {};
    const filter = Object.fromEntries(Object.entries(params.filter ?? {}).filter(([, value]) => value !== ''));

    if (params.sort) out.sort = params.sort;
    if (params.q) out.q = params.q;
    if (Object.keys(filter).length) out.filter = filter;

    return out;
  }

  protected writeUrl(page: number): void {
    if (!this.syncUrl) return;

    const query = readQuery();

    [...query.keys()].filter((key) => FILTER_PARAM.test(key) || ['sort', 'q', 'page'].includes(key)).forEach((key) => query.delete(key));

    if (this.params.sort) query.set('sort', this.params.sort);
    if (this.params.q) query.set('q', this.params.q);
    Object.entries(this.withClearedDefaults(this.params.filter)).forEach(([key, value]) => {
      const [param, sent] = this.filterParam(key, value);
      query.set(`filter[${param}]`, sent);
    });
    if (page > 1) query.set('page', String(page));

    writeQuery(query);
  }
}
