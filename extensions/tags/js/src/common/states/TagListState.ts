import app from 'flarum/common/app';
import type Tag from '../../common/models/Tag';

export default class TagListState {
  loadedIncludes?: Set<string>;
  protected pending: Promise<Tag[]> | null = null;

  async load(includes: string[] = []): Promise<Tag[]> {
    // If the request in flight fails, so does every load waiting for it, rather than each asking again.
    if (this.pending) {
      return this.pending.then(() => this.load(includes));
    }

    if (!this.loadedIncludes) {
      return this.request(includes);
    }

    const unloadedIncludes = includes.filter((include) => !this.loadedIncludes!.has(include));

    if (unloadedIncludes.length === 0) {
      return Promise.resolve(app.store.all<Tag>('tags'));
    }

    return this.request(unloadedIncludes);
  }

  protected request(includes: string[]): Promise<Tag[]> {
    this.pending = this.query(includes).finally(() => (this.pending = null));

    return this.pending;
  }

  async query(includes: string[] = []): Promise<Tag[]> {
    return app.store.find<Tag[]>('tags', { include: includes.join(',') }).then((val: Tag | Tag[]) => {
      const tags = Array.isArray(val) ? val : [val];
      this.loadedIncludes ??= new Set();
      includes.forEach((include) => this.loadedIncludes!.add(include));
      return tags;
    });
  }
}
