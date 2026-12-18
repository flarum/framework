import { jest } from '@jest/globals';

export interface HeldRequest {
  /**
   * The arguments the method was called with.
   */
  args: any[];

  /**
   * Settle the request, then let the callbacks waiting on it run.
   */
  resolve(value?: unknown): Promise<void>;
  reject(error?: unknown): Promise<void>;
}

/**
 * Replace `object[method]` with one whose calls stay pending until the test
 * settles them, so a test can check what happens while a request is in flight
 * and with either response order. Undo it with `jest.restoreAllMocks()`.
 *
 *     const requests = holdRequests(app.store, 'find');
 *     state.loadMore();
 *     await requests[0].resolve([]);
 */
export function holdRequests(object: any, method: string): HeldRequest[] {
  const held: HeldRequest[] = [];

  jest.spyOn(object, method).mockImplementation(
    (...args: any[]) =>
      new Promise((resolve, reject) => {
        held.push({
          args,
          resolve: (value) => (resolve(value), settled()),
          reject: (error = new Error('Request failed')) => (reject(error), settled()),
        });
      })
  );

  return held;
}

/**
 * Wait until the promise callbacks queued so far, and timers set for now, have run.
 * Uses a real timer: with jest.useFakeTimers() it never resolves.
 */
export function settled(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}
