import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from '../../../../src/admin';
import { queueHealthAlerts } from '../../../../src/admin/utils/queueHealth';
import extractText from '../../../../src/common/utils/extractText';

beforeAll(() => bootstrapAdmin());

function alertKeys(includeSyncInDebug = false): string[] {
  return queueHealthAlerts(includeSyncInDebug)
    .toArray()
    .map((item) => item.itemName);
}

function alertText(key: string): string {
  const { content } = queueHealthAlerts(true).get(key);

  return extractText(content);
}

describe('queueHealthAlerts', () => {
  beforeAll(() => {
    app.boot();
  });

  beforeEach(() => {
    Object.assign(app.data, {
      queueDriver: 'sync',
      debugEnabled: false,
      schedulerState: 'never-run',
      queueBacklog: null,
      queueWorkerActive: false,
      pausedQueues: [],
    });
  });

  test('it warns about the sync driver', () => {
    expect(alertKeys()).toEqual(['sync']);
  });

  test('it leaves the sync warning out in debug mode unless asked for it', () => {
    app.data.debugEnabled = true;

    expect(alertKeys()).toEqual([]);
    expect(alertKeys(true)).toEqual(['sync']);
  });

  test('the sync warning says whether the scheduler is ready', () => {
    expect(alertText('sync')).toContain('no recent record of it running');

    app.data.schedulerState = 'active';

    expect(alertText('sync')).toContain('Your scheduler is running');
  });

  test('it says nothing about other drivers', () => {
    app.data.queueDriver = 'redis';
    app.data.queueBacklog = { age: 3600, queue: 'default' };

    expect(alertKeys()).toEqual([]);
  });

  test('it says nothing about a database queue keeping up', () => {
    app.data.queueDriver = 'database';

    expect(alertKeys()).toEqual([]);
  });

  test('a backlog with no worker is not being processed', () => {
    app.data.queueDriver = 'database';
    app.data.queueBacklog = { age: 300, queue: 'default' };

    expect(alertKeys()).toEqual(['notProcessing']);
    expect(alertText('notProcessing')).toContain('has been waiting 5 minutes');
    expect(alertText('notProcessing')).toContain('no record of the scheduler running');

    app.data.schedulerState = 'inactive';

    expect(alertText('notProcessing')).toContain("Check the scheduler's cron job");
  });

  test('a backlog while a worker runs is falling behind, even if the scheduler looks inactive', () => {
    app.data.queueDriver = 'database';
    app.data.queueBacklog = { age: 900, queue: 'exports' };
    app.data.queueWorkerActive = true;
    app.data.schedulerState = 'inactive';

    expect(alertKeys()).toEqual(['backlog']);
    expect(alertText('backlog')).toContain('A job on the exports queue has been waiting 15 minutes');
  });

  test('it says nothing about a backlog while every queue is paused', () => {
    app.data.queueDriver = 'database';
    app.data.queueBacklog = { age: 900, queue: 'default' };
    app.data.pausedQueues = ['*'];

    expect(alertKeys()).toEqual([]);
  });

  test('pausing the late queue clears its alert', () => {
    app.data.queueDriver = 'database';
    app.data.queueBacklog = { age: 900, queue: 'exports' };
    app.data.pausedQueues = ['default'];

    expect(alertKeys()).toEqual(['notProcessing']);

    app.data.pausedQueues = ['exports'];

    expect(alertKeys()).toEqual([]);
  });
});
