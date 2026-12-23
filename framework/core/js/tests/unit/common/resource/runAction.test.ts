import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import ItemList from '../../../../src/common/utils/ItemList';
import type { ResourceAction } from '../../../../src/common/resource/actions';
import { ConcurrentBulkRunner, type BulkActionContext } from '../../../../src/common/resource/BulkRunner';
import {
  actionConfirmation,
  actionLabel,
  executeAction,
  isActionRunning,
  needsConfirmation,
  partitionByAction,
} from '../../../../src/common/resource/runAction';
import { bootAdmin } from './fixtures';

class Thing extends Model {}

function thing(id: string, attributes: Record<string, unknown> = {}): Thing {
  return app.store.pushObject<Thing>({ type: 'things', id, attributes } as any)!;
}

describe('running resource actions', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  test('labels and confirmations take the count; applies() splits applicable from skipped', () => {
    const action: ResourceAction<Thing> = {
      key: 'archive',
      label: (count) => `Archive ${count}`,
      confirm: (count) => `Archive ${count} things?`,
      applies: (model) => model.attribute('live') === true,
      run: async () => {},
    };

    expect(actionLabel(action, 3)).toBe('Archive 3');
    expect(actionConfirmation(action, 2)).toBe('Archive 2 things?');
    expect(needsConfirmation({ key: 'x', label: 'X', run: async () => {} })).toBe(false);

    const live = thing('5', { live: true });
    const draft = thing('6', { live: false });

    expect(partitionByAction(action, [live, draft])).toEqual({ applicable: [live], skipped: [draft] });
  });

  test('executeAction runs with the values, shows the summary with the action and reloads the page', async () => {
    const run = jest.fn((_model: Thing, _values: Record<string, unknown>) => Promise.resolve());
    const action: ResourceAction<Thing> = { key: 'tag', label: 'Tag', fields: () => new ItemList(), run };
    const list = { gotoAfterRemoval: jest.fn(() => Promise.resolve()) } as any;
    const showResult = jest.fn();
    const context: BulkActionContext<Thing> = { list, runner: new ConcurrentBulkRunner(), showResult, runAction: jest.fn() as any };
    const a = thing('7');
    const b = thing('8');

    const summary = await executeAction(action, [a], [b], { tag: 'red' }, context);

    expect(run).toHaveBeenCalledWith(a, { tag: 'red' });
    expect(summary).toEqual({ ok: [a], failed: [], skipped: [b] });
    expect(showResult).toHaveBeenCalledWith(summary, action);
    // Nothing was removed, so the same page reloads.
    expect(list.gotoAfterRemoval).toHaveBeenCalledWith(0);
  });

  test('a second run for a record already running returns the run in flight; runs on other records are tracked apart', async () => {
    const pending: (() => void)[] = [];
    const run = jest.fn(() => new Promise<void>((resolve) => pending.push(resolve)));
    const action: ResourceAction<Thing> = { key: 'ping', label: 'Ping', run };
    const list = { gotoAfterRemoval: jest.fn(() => Promise.resolve()) } as any;
    const context: BulkActionContext<Thing> = { list, runner: new ConcurrentBulkRunner(), showResult: jest.fn(), runAction: jest.fn() as any };
    const a = thing('21');
    const b = thing('22');

    const first = executeAction(action, [a], [], {}, context);
    const again = executeAction(action, [a, b], [], {}, context);
    const other = executeAction(action, [b], [], {}, context);

    expect(again).toBe(first);
    expect(run).toHaveBeenCalledTimes(2);
    expect([isActionRunning(list, 'ping', a), isActionRunning(list, 'ping', b), isActionRunning(list, 'other', a)]).toEqual([true, true, false]);

    pending[0]();
    await first;

    // The first run ending does not clear the one still running.
    expect([isActionRunning(list, 'ping', a), isActionRunning(list, 'ping', b), isActionRunning(list, 'ping')]).toEqual([false, true, true]);

    pending[1]();
    await other;

    expect(isActionRunning(list)).toBe(false);
  });
});
