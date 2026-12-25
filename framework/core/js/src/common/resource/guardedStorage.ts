/**
 * JSON values in `localStorage` whose reads and writes never throw. Writes are also kept in memory,
 * which is read first, so a value whose write failed (private mode, quota, a sandboxed frame) still
 * reads back for the session.
 */
export default class GuardedStorage {
  protected memory = new Map<string, unknown>();

  /** Undefined when there is no value or it is unreadable. */
  read(key: string): unknown {
    if (this.memory.has(key)) return JSON.parse(JSON.stringify(this.memory.get(key)));

    try {
      const raw = window.localStorage.getItem(key);

      return raw === null ? undefined : JSON.parse(raw);
    } catch {
      return undefined;
    }
  }

  write(key: string, value: unknown): void {
    this.memory.set(key, value);

    try {
      window.localStorage.setItem(key, JSON.stringify(value));
    } catch {
      // The in-memory value lasts for the session.
    }
  }

  /** Clears the memory, not `localStorage`. */
  clear(): void {
    this.memory.clear();
  }
}
