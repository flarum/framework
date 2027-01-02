import { ConcurrentBulkRunner } from '../../../../src/common/resource/BulkRunner';

test('ConcurrentBulkRunner runs at most 3 at a time and reports a failure without stopping', async () => {
  const failure = new Error('refused');
  const progress: [number, number][] = [];
  let inFlight = 0;
  let maxInFlight = 0;

  const operation = async (model: number) => {
    maxInFlight = Math.max(maxInFlight, ++inFlight);
    // The later ones finish first.
    await new Promise((resolve) => setTimeout(resolve, 5 * (6 - model)));
    inFlight--;

    if (model === 3) throw failure;
  };

  const result = await new ConcurrentBulkRunner().run([1, 2, 3, 4, 5], operation, (done, total) => progress.push([done, total]));

  expect(result).toEqual({ ok: [1, 2, 4, 5], failed: [{ model: 3, error: failure }] });
  expect(maxInFlight).toBe(3);
  expect(progress.at(-1)).toEqual([5, 5]);
});
