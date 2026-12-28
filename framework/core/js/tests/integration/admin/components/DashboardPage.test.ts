import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import DashboardPage from '../../../../src/admin/components/DashboardPage';
import { app } from '../../../../src/admin';
import { streamingCheck } from '../../../../src/admin/utils/streamingCheck';
import { jest } from '@jest/globals';
import mq from 'mithril-query';

beforeAll(() => bootstrapAdmin());

describe('DashboardPage', () => {
  beforeAll(() => {
    app.boot();
  });

  beforeEach(() => {
    // Checked already this session, so the page doesn't ask the server.
    streamingCheck.status = 'streamed';
    streamingCheck.verdict = 'streamed';
  });

  test('it renders', () => {
    const page = mq(DashboardPage);

    expect(page).toHaveElement('.DashboardPage');
    expect(page).not.toHaveElement('.StreamingWarningWidget');
  });

  test('it checks for streaming without the loading alert, but not when asked to', async () => {
    let background = false;
    const seen: boolean[] = [];
    jest.spyOn(flarum.reg, 'inBackground').mockImplementation((load: () => any) => {
      background = true;
      const result = load();
      background = false;
      return result;
    });
    jest.spyOn(streamingCheck, 'run').mockImplementation(async () => void seen.push(background));
    streamingCheck.status = 'idle';

    await streamingCheck.runOnce();
    await streamingCheck.run();
    jest.restoreAllMocks();

    expect(seen).toEqual([true, false]);
  });

  test('it warns when the server holds streamed responses back', () => {
    streamingCheck.status = 'buffered';
    streamingCheck.verdict = 'buffered';

    expect(mq(DashboardPage)).toHaveElement('.StreamingWarningWidget');
  });

  test('it keeps the warning while checking again', () => {
    streamingCheck.status = 'checking';
    streamingCheck.verdict = 'buffered';

    expect(mq(DashboardPage)).toHaveElement('.StreamingWarningWidget');
  });

  describe('with the streaming warning disabled in config.php', () => {
    beforeEach(() => {
      app.data.streamingWarningDisabled = true;
    });

    afterEach(() => {
      app.data.streamingWarningDisabled = false;
      jest.restoreAllMocks();
    });

    test('it does not warn, even after a buffered verdict', () => {
      streamingCheck.status = 'buffered';
      streamingCheck.verdict = 'buffered';

      expect(mq(DashboardPage)).not.toHaveElement('.StreamingWarningWidget');
    });

    test('it does not warn when another stream reports buffering', () => {
      const page = mq(DashboardPage);

      streamingCheck.note('buffered');
      page.redraw();

      expect(page).not.toHaveElement('.StreamingWarningWidget');
    });

    test('it does not ask the server', () => {
      const run = jest.spyOn(streamingCheck, 'run').mockResolvedValue();
      streamingCheck.status = 'idle';

      mq(DashboardPage);

      expect(run).not.toHaveBeenCalled();
    });
  });

  test('it asks the server when it has not checked this session', () => {
    const run = jest.spyOn(streamingCheck, 'run').mockResolvedValue();
    streamingCheck.status = 'idle';

    mq(DashboardPage);

    expect(run).toHaveBeenCalledTimes(1);

    jest.restoreAllMocks();
  });

  test('it shows queue warnings', () => {
    Object.assign(app.data, { queueDriver: 'sync', debugEnabled: false, schedulerState: 'active', queueBacklog: null, queueWorkerActive: false });

    expect(mq(DashboardPage)).toHaveElement('.QueueHealthWidget');

    app.data.queueDriver = 'database';

    expect(mq(DashboardPage)).not.toHaveElement('.QueueHealthWidget');
  });
});
