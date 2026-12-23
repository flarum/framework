import type Model from '../../Model';
import { isSearchableType } from '../descriptor';
import RelationInput, { type RelationPages } from './RelationInput';

/**
 * The paged, searchable records of one related type, outside a component: what `RelationInput`
 * loads, for menus that render the records as their own items (the resource table's relationship
 * filter). Searches send `filter[q]`; "Load more" appends the next page; only the latest request
 * lands.
 */
export default class RelationOptions implements RelationPages {
  items: Model[] = [];
  hasMore: boolean = false;
  isLoading: boolean = false;
  loaded: boolean = false;
  /** The last request failed; `retry()` loads again. */
  failed: boolean = false;
  query: string = '';

  protected searchTimeout: ReturnType<typeof setTimeout> | null = null;
  protected requestCount: number = 0;

  constructor(
    readonly type: string,
    readonly pageSize: number = RelationInput.PAGE_SIZE
  ) {}

  searchable(): boolean {
    return isSearchableType(this.type);
  }

  /** The first page, once. */
  ensureLoaded(): void {
    if (!this.loaded && !this.isLoading) this.loadItems();
  }

  search(query: string): void {
    this.query = query;
    this.hasMore = false;

    // Drop any response still in flight for the previous query.
    this.requestCount++;
    this.isLoading = false;

    this.cancel();
    this.searchTimeout = setTimeout(() => this.loadItems(), RelationInput.SEARCH_DELAY);
  }

  cancel(): void {
    if (this.searchTimeout) clearTimeout(this.searchTimeout);
    this.searchTimeout = null;
  }

  fetchPage(offset: number): Promise<{ items: Model[]; hasMore: boolean }> {
    return RelationInput.fetchPage(this.type, { offset, limit: this.pageSize, query: this.query });
  }

  /** Loads again after a failure: the next page when items are shown, else the first. */
  retry(): Promise<void> {
    return this.load(this.items.length > 0 && this.loaded);
  }

  loadItems(): Promise<void> {
    return this.load(false);
  }

  loadMore(): Promise<void> {
    return this.load(true);
  }

  protected load(append: boolean): Promise<void> {
    const request = ++this.requestCount;

    return RelationInput.loadPage(
      this,
      append,
      (offset) => this.fetchPage(offset),
      () => request === this.requestCount
    );
  }
}
