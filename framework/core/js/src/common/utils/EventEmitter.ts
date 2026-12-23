export default class EventEmitter {
  // No prototype, so event names such as `toString` are not found on Object.prototype.
  protected events: any = Object.create(null);

  public constructor() {
    this.events = Object.create(null);
  }

  public on(event: string, listener: Function): EventEmitter {
    if (!this.events[event]) {
      this.events[event] = [];
    }

    this.events[event].push(listener);

    return this;
  }

  public off(event: string, listener: Function): EventEmitter {
    if (this.events[event]) {
      this.events[event] = this.events[event].filter((l: Function) => l !== listener);
    }

    return this;
  }

  public emit(event: string, ...args: any[]): void {
    if (this.events[event]) {
      this.events[event].forEach((listener: Function) => listener(...args));
    }
  }
}
