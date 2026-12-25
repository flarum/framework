import GuardedStorage from './guardedStorage';

/**
 * The columns of a resource table the user has explicitly shown or hidden, per resource type. A column
 * the user never toggled is not stored and follows its `hidden` default.
 */
export default class ColumnPreferences {
  protected static storage = new GuardedStorage();

  static key(type: string): string {
    return `flarum.resourceTable.${type}.columns`;
  }

  /** The explicit choices by column key, which may name columns that no longer exist. */
  static load(type: string): Map<string, boolean> {
    return this.parse(this.storage.read(this.key(type)));
  }

  static save(type: string, choices: Map<string, boolean>): void {
    this.storage.write(this.key(type), Object.fromEntries(choices));
  }

  /**
   * Forget the in-memory values, for tests.
   *
   * @internal
   */
  static clear(): void {
    this.storage.clear();
  }

  protected static parse(value: unknown): Map<string, boolean> {
    const choices = new Map<string, boolean>();

    if (value !== null && typeof value === 'object' && !Array.isArray(value)) {
      Object.entries(value).forEach(([key, visible]) => typeof visible === 'boolean' && choices.set(key, visible));
    }

    return choices;
  }
}
