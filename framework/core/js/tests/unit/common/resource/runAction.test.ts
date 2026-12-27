import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import type { ResourceAction } from '../../../../src/common/resource/actions';
import { ConcurrentBulkRunner, type BulkActionContext } from '../../../../src/common/resource/BulkRunner';
import {
  actionConfirmation,
  actionLabel,
  actionTitle,
  executeAction,
  isActionRunning,
  needsConfirmation,
  partitionByAction,
} from '../../../../src/common/resource/runAction';
import { bootAdmin } from './fixtures';

class Thing extends Model {}

const [first, second] = ['1', '2'].map((id) => Object.assign(new Thing({ type: 'things', id, attributes: { live: id === '1' } }), { exists: true }));

function contextFor(list: Record<string, unknown>): BulkActionContext<Thing> {
  return { list: list as any, runner: new ConcurrentBulkRunner(), showResult: jest.fn(), runAction: jest.fn() as any };
}

describe('running resource actions', () => {
  beforeAll(() => bootAdmin());

  test('labels, titles and confirmations take the count', () => {
    const action: ResourceAction<Thing> = {
      key: 'archive',
      label: (count) => `Archive ${count}`,
      confirmTitle: (count) => `Archive ${count} things?`,
      confirm: (count) => `${count} things will be hidden.`,
    };

    expect(actionLabel(action, 3)).toBe('Archive 3');
    expect(actionTitle(action, 2)).toBe('Archive 2 things?');
    expect(actionConfirmation(action, 2)).toBe('2 things will be hidden.');
  });

  test('the generic question is asked unless a confirmTitle asks one', () => {
    const plain: ResourceAction<Thing> = { key: 'x', label: 'X' };
    const asking = { ...plain, confirmTitle: 'Do X?' };

    expect(needsConfirmation(plain)).toBe(false);
    expect(actionTitle(plain, 2)).toBe('X');
    expect(actionConfirmation(plain, 2)).toEqual(app.translator.trans('core.lib.resource.bulk.confirmation', { count: 2, label: 'X' }));

    expect(needsConfirmation(asking)).toBe(true);
    expect(actionConfirmation(asking, 2)).toBeUndefined();
  });

  test('applies() splits the records', () => {
    const action: ResourceAction<Thing> = { key: 'x', label: 'X', applies: (model) => model.attribute('live') === true };

    expect(partitionByAction(action, [first, second])).toEqual({ applicable: [first], skipped: [second] });
  });

  test('a run gets the values, shows its summary and reloads the list, even if the reload fails', async () => {
    const run = jest.fn(() => Promise.resolve());
    const action: ResourceAction<Thing> = { key: 'tag', label: 'Tag', run };
    const context = contextFor({ gotoAfterRemoval: jest.fn(() => Promise.reject(new Error('500'))) });

    const summary = await executeAction(action, [first], [second], { tag: 'red' }, context);

    expect(run).toHaveBeenCalledWith(first, { tag: 'red' });
    expect(summary).toEqual({ ok: [first], failed: [], skipped: [second] });
    expect(context.showResult).toHaveBeenCalledWith(summary, action);
    expect(context.list.gotoAfterRemoval).toHaveBeenCalledWith(0);
  });

  test('an action runs once at a time for a record, apart from the other records', async () => {
    const finish: (() => void)[] = [];
    const run = jest.fn(() => new Promise<void>((resolve) => finish.push(resolve)));
    const action: ResourceAction<Thing> = { key: 'ping', label: 'Ping', run };
    const context = contextFor({ gotoAfterRemoval: () => Promise.resolve() });
    const running = () => [first, second].map((model) => isActionRunning(context.list, 'ping', model));

    const inFlight = executeAction(action, [first], [], {}, context);
    const other = executeAction(action, [second], [], {}, context);

    expect(executeAction(action, [first, second], [], {}, context)).toBe(inFlight);
    expect(run).toHaveBeenCalledTimes(2);
    expect(running()).toEqual([true, true]);
    expect(isActionRunning(context.list, 'other', first)).toBe(false);

    finish[0]();
    await inFlight;

    expect(running()).toEqual([false, true]);

    finish[1]();
    await other;

    expect(isActionRunning(context.list)).toBe(false);
  });
});
