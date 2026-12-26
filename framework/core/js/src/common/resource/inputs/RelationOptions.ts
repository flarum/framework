import type Model from '../../Model';
import { isSearchableType } from '../descriptor';
import RelationInput, { type RelationPages } from './RelationInput';

/** The paged, searchable records of one related type, for menus that render them as their own items. */
export default class RelationOptions implements RelationPages {
  items: Model[] = [];
  hasMore: boolean = false;
  isLoading: boolean = false;
  loaded: boolean = false;
  /** The last load failed. Only `retry()` leaves it true while it loads. */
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

  ensureLoaded(): void {
    if (!this.loaded && !this.isLoading) this.loadItems();
  }

  search(query: string): void {
    this.query = query;
    this.loaded = false;
    this.hasMore = false;
    this.failed = false;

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

  /** After a failure: the next page after a failed "Load more", else the first. */
  retry(): Promise<void> {
    return this.load(this.items.length > 0 && this.loaded);
  }

  loadItems(): Promise<void> {
    this.failed = false;

    return this.load(false);
  }

  loadMore(): Promise<void> {
    this.failed = false;

    return this.load(true);
  }

  protected load(append: boolean): Promise<void> {
    if (!append) this.cancel();

    const request = ++this.requestCount;

    return RelationInput.loadPage(
      this,
      append,
      (offset) => this.fetchPage(offset),
      () => request === this.requestCount
    );
  }
}
