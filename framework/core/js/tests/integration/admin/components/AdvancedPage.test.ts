import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import AdvancedPage from '../../../../src/admin/components/AdvancedPage';
import EditScheduledTaskModal from '../../../../src/admin/components/EditScheduledTaskModal';
import ModalManager from '../../../../src/common/components/ModalManager';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';

beforeAll(() => bootstrapAdmin());

describe('AdvancedPage', () => {
  beforeAll(() => {
    app.boot();
  });

  test('it renders', () => {
    const page = mq(AdvancedPage);

    expect(page).toHaveElement('.AdvancedPage');
  });

  test('token lifetime units use the Select component', () => {
    app.data.accessTokenLifetimes = [
      { type: 'session', lifetime: 3600 },
      { type: 'session_remember', lifetime: 157680000 },
    ];

    const page = mq(AdvancedPage);

    expect(page).toHaveElement('.SessionLifetime-unit.Select');
    expect(page.find('.SessionLifetime-unit .Select-caret')).toHaveLength(2);
    expect(page).toHaveElement('.SessionLifetime-unit option[value="days"]');
  });

  test('changing a token lifetime unit keeps the number', () => {
    app.data.accessTokenLifetimes = [{ type: 'session', lifetime: 3 * 3600 }];

    const page = mq(AdvancedPage);
    const select = page.first('.SessionLifetime-unit select') as HTMLSelectElement;

    select.removeAttribute('value');
    select.value = 'days';
    const change = select.ownerDocument.createEvent('Event');
    change.initEvent('change', true, true);
    select.dispatchEvent(change);
    page.redraw();

    expect((page.first('.SessionLifetime-value') as HTMLInputElement).value).toBe('3');
    expect((page.first('.SessionLifetime-unit select') as HTMLSelectElement).value).toBe('days');
  });

  test('renders scheduler tasks with overridden and locked states', () => {
    app.data.schedulerTimezones = ['UTC', 'Asia/Singapore', 'America/New_York'];
    app.data.schedulerTasks = [
      {
        id: 'queue:work',
        command: 'queue:work',
        args: ['--once'],
        description: 'Process queue jobs',
        extension: null,
        expression: '* * * * *',
        defaultExpression: '* * * * *',
        timezone: 'UTC',
        defaultTimezone: null,
        overridden: false,
        overridable: false,
        withoutOverlapping: false,
        nextRunAt: '2026-12-11T01:00:00+00:00',
      },
      {
        id: 'gdpr:erase',
        command: 'gdpr:process-erase-requests',
        args: [],
        description: 'Process user erasure requests',
        extension: 'flarum-gdpr',
        expression: '30 2 * * *',
        defaultExpression: '0 0 * * *',
        timezone: 'Asia/Singapore',
        defaultTimezone: null,
        overridden: true,
        overridable: true,
        withoutOverlapping: true,
        nextRunAt: '2026-12-12T02:30:00+08:00',
      },
    ];

    const page = mq(AdvancedPage);

    expect(page).toHaveElement('.SchedulerTasks-list');
    expect(page.find('.SchedulerTask')).toHaveLength(2);
    expect(page).toHaveElement('.SchedulerTask--locked');
    expect(page).toHaveElement('.SchedulerTask--overridden');
    expect(page.find('.SchedulerTask-edit')).toHaveLength(1);
    expect(page.first('.SchedulerTask--overridden').textContent).toContain('30 2 * * *');
    expect(page.first('.SchedulerTask--overridden').textContent).toContain('Asia/Singapore');
  });

  test('EditScheduledTaskModal populates expression and submits override', async () => {
    app.data.schedulerTimezones = ['UTC', 'Asia/Singapore'];
    app.data.settings['scheduler.timezone'] = 'UTC';
    app.modal.close();

    const originalRequest = app.request;
    const requests: any[] = [];
    app.request = ((options: any) => {
      requests.push(options);
      return Promise.resolve({
        data: [
          {
            ...task,
            expression: '15 3 * * *',
            timezone: 'Asia/Singapore',
            overridden: true,
            nextRunAt: '2026-12-12T03:15:00+08:00',
          },
        ],
      });
    }) as any;

    const task = {
      id: 'gdpr:erase',
      command: 'gdpr:process-erase-requests',
      args: [],
      description: null,
      extension: 'flarum-gdpr',
      expression: '0 0 * * *',
      defaultExpression: '0 0 * * *',
      timezone: 'UTC',
      defaultTimezone: null,
      overridden: false,
      overridable: true,
      withoutOverlapping: true,
      nextRunAt: '2026-12-12T00:00:00+00:00',
    };

    const manager = mq(ModalManager, { state: app.modal });
    app.modal.show(EditScheduledTaskModal, { task });
    manager.redraw();

    const expressionInput = manager.first('.EditScheduledTaskModal-expression') as HTMLInputElement;
    expect(expressionInput.value).toBe('0 0 * * *');
    expect(manager).not.toHaveElement('.EditScheduledTaskModal-reset');

    expressionInput.value = '15 3 * * *';
    const inputEvent = expressionInput.ownerDocument.createEvent('Event');
    inputEvent.initEvent('input', true, true);
    expressionInput.dispatchEvent(inputEvent);
    manager.redraw();

    const form = manager.first('form');
    const submitEvent = form.ownerDocument.createEvent('Event');
    submitEvent.initEvent('submit', true, true);
    form.dispatchEvent(submitEvent);

    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(requests).toHaveLength(1);
    expect(requests[0].method).toBe('PATCH');
    expect(requests[0].url).toContain('/scheduler/tasks');
    expect(requests[0].body).toEqual({
      id: 'gdpr:erase',
      expression: '15 3 * * *',
      timezone: null,
    });

    app.request = originalRequest;
  });

  test('lazy-loads scheduler tasks and timezones when absent', async () => {
    delete app.data.schedulerTasks;
    delete app.data.schedulerTimezones;

    const originalRequest = app.request;
    const requests: any[] = [];
    app.request = ((options: any) => {
      requests.push(options);
      return Promise.resolve({
        data: [
          {
            id: 'cache:clear',
            command: 'cache:clear',
            args: [],
            description: null,
            extension: null,
            expression: '0 0 * * *',
            defaultExpression: '0 0 * * *',
            timezone: 'Asia/Tokyo',
            defaultTimezone: null,
            overridden: false,
            overridable: true,
            withoutOverlapping: false,
            nextRunAt: '2026-12-12T00:00:00+09:00',
          },
        ],
        meta: {
          timezones: ['UTC', 'Asia/Tokyo'],
        },
      });
    }) as any;

    const page = mq(AdvancedPage);

    await new Promise((resolve) => setTimeout(resolve, 0));
    page.redraw();

    expect(requests).toHaveLength(1);
    expect(requests[0].method).toBe('GET');
    expect(requests[0].url).toContain('/scheduler');
    expect(app.data.schedulerTimezones).toEqual(['UTC', 'Asia/Tokyo']);
    expect(page.find('.SchedulerTask')).toHaveLength(1);

    app.request = originalRequest;
  });

  test('ignores stale scheduler refresh responses', async () => {
    delete app.data.schedulerTasks;

    let resolveFirst!: (value: any) => void;
    let resolveSecond!: (value: any) => void;
    let call = 0;

    const originalRequest = app.request;
    app.request = (() => {
      call++;
      return new Promise((resolve) => {
        if (call === 1) resolveFirst = resolve;
        else resolveSecond = resolve;
      });
    }) as any;

    const page = new AdvancedPage();
    const first = page.refreshSchedulerTasks();
    const second = page.refreshSchedulerTasks();

    resolveSecond({
      data: [
        {
          id: 'newer',
          command: 'cache:clear',
          args: [],
          description: null,
          extension: null,
          expression: '0 3 * * *',
          defaultExpression: '0 0 * * *',
          timezone: 'Asia/Singapore',
          defaultTimezone: null,
          overridden: true,
          overridable: true,
          withoutOverlapping: false,
          nextRunAt: null,
        },
      ],
    });
    await second;

    resolveFirst({
      data: [
        {
          id: 'stale',
          command: 'cache:clear',
          args: [],
          description: null,
          extension: null,
          expression: '0 0 * * *',
          defaultExpression: '0 0 * * *',
          timezone: 'UTC',
          defaultTimezone: null,
          overridden: false,
          overridable: true,
          withoutOverlapping: false,
          nextRunAt: null,
        },
      ],
    });
    await first;

    expect(app.data.schedulerTasks![0].id).toBe('newer');
    expect(page.schedulerLoading).toBe(false);

    app.request = originalRequest;
  });
});
