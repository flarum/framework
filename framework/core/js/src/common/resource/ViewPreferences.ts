import GuardedStorage from './guardedStorage';

export interface SavedView {
  sort?: string;
  /** `''` marks a filter the user cleared, so its `default` does not come back. */
  filter?: Record<string, string>;
}

/** The filters and sort the user last picked on a list, per resource type. */
export default class ViewPreferences {
  protected static storage = new GuardedStorage();

  static key(type: string): string {
    return `flarum.resourceTable.${type}.view`;
  }

  /** May name filters and sorts that no longer exist. */
  static load(type: string): SavedView | null {
    return this.parse(this.storage.read(this.key(type)));
  }

  static save(type: string, view: SavedView): void {
    this.storage.write(this.key(type), this.copy(view));
  }

  /** @internal For tests. */
  static clear(): void {
    this.storage.clear();
  }

  protected static copy(view: SavedView): SavedView {
    const out: SavedView = {};

    if (view.sort) out.sort = view.sort;
    if (view.filter && Object.keys(view.filter).length) out.filter = { ...view.filter };

    return out;
  }

  protected static parse(value: unknown): SavedView | null {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) return null;

    const { sort, filter } = value as Record<string, unknown>;
    const view: SavedView = {};

    if (typeof sort === 'string' && sort !== '') view.sort = sort;

    if (filter !== null && typeof filter === 'object' && !Array.isArray(filter)) {
      const entries = Object.entries(filter).filter(([, filterValue]) => typeof filterValue === 'string');

      if (entries.length) view.filter = Object.fromEntries(entries) as Record<string, string>;
    }

    return view;
  }
}
