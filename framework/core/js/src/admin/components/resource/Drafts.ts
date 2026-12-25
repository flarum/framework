/**
 * Text typed into debounced inputs, by key. It is kept until its commit has settled, so that a redraw
 * in between does not revert the input.
 */
export default class Drafts {
  protected static readonly DELAY = 300;

  protected values: Record<string, string> = {};
  protected timers: Record<string, ReturnType<typeof setTimeout>> = {};

  has(key: string): boolean {
    return key in this.values;
  }

  get(key: string, committed: () => string): string {
    return this.has(key) ? this.values[key] : committed();
  }

  /** Commits `value` once typing pauses. */
  set(key: string, value: string, commit: (value: string) => Promise<unknown>): void {
    this.values[key] = value;

    clearTimeout(this.timers[key]);

    const timer = setTimeout(() => {
      commit(value)
        // A failed request has already shown its error.
        .catch(() => {})
        .finally(() => {
          if (this.timers[key] === timer) {
            delete this.timers[key];
            delete this.values[key];
          }
          m.redraw();
        });
      m.redraw();
    }, Drafts.DELAY);

    this.timers[key] = timer;
  }

  /** Drops the drafts whose key passes `test`, without committing them. */
  discard(test: (key: string) => boolean = () => true): void {
    Object.keys(this.values)
      .filter(test)
      .forEach((key) => {
        clearTimeout(this.timers[key]);
        delete this.timers[key];
        delete this.values[key];
      });
  }
}
