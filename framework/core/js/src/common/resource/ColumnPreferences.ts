import GuardedStorage from './guardedStorage';

/** Only what the user toggled is stored; the other columns follow their `hidden` default. */
export default class ColumnPreferences {
  protected static storage = new GuardedStorage();

  static key(type: string): string {
    return `flarum.resourceTable.${type}.columns`;
  }

  /** May name columns that no longer exist. */
  static load(type: string): Map<string, boolean> {
    return this.parse(this.storage.read(this.key(type)));
  }

  static save(type: string, choices: Map<string, boolean>): void {
    this.storage.write(this.key(type), Object.fromEntries(choices));
  }

  /** @internal For tests. */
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
