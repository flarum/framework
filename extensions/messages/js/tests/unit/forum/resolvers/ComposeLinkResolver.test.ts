import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import PageState from 'flarum/common/states/PageState';
import Component from 'flarum/common/Component';
import { jest } from '@jest/globals';
import commonExtenders from '../../../../src/common/extend';
import ComposeLinkResolver from '../../../../src/forum/resolvers/ComposeLinkResolver';
import { openQueuedComposeLink } from '../../../../src/forum/utils/openComposeLink';

class Page extends Component {
  view() {
    return null;
  }
}

beforeAll(() => {
  bootstrapForum();
  app.boot();

  commonExtenders.forEach((extender: any) => extender.extend(app, { name: 'flarum-messages', exports: {} } as any));
  app.routes.messages = { path: '/messages', component: Page };
});

let routeSet: jest.SpiedFunction<any>;
let back: jest.SpiedFunction<any>;
let confirmExit: jest.SpiedFunction<any>;
let hide: jest.SpiedFunction<any>;
let show: jest.SpiedFunction<any>;
let alert: jest.SpiedFunction<any>;
let load: jest.SpiedFunction<any>;

beforeEach(() => {
  app.session.user!.pushAttributes({ canSendAnyMessage: true });
  app.current = new PageState(Page, { routeName: 'discussion' });

  routeSet = jest.spyOn(m.route, 'set').mockImplementation(() => {});
  back = jest.spyOn(window.history, 'back').mockImplementation(() => {});
  confirmExit = jest.spyOn(app.composer, 'confirmExit').mockResolvedValue(true);
  hide = jest.spyOn(app.composer, 'hide').mockImplementation(() => {});
  show = jest.spyOn(app.composer, 'show').mockImplementation(() => {});
  alert = jest.spyOn(app.alerts, 'show').mockImplementation(() => 0 as any);
  load = jest.spyOn(app.composer, 'load').mockResolvedValue(undefined);
  jest.spyOn(app.composer, 'isVisible').mockReturnValue(false);
  jest.spyOn(app.store, 'find').mockResolvedValue([] as any);
});

afterEach(() => jest.restoreAllMocks());

/** What the messages page would open, once it starts. */
async function queued() {
  openQueuedComposeLink();
  await new Promise((resolve) => setTimeout(resolve, 0));

  return load.mock.calls[0]?.[1] as any;
}

const match = () => new ComposeLinkResolver(Page, 'messages.compose').onmatch({}, '/messages/compose?to=alice&content=Hi?+there', '/messages/compose');

describe('ComposeLinkResolver', () => {
  it('leaves a guest on the link, to log in', async () => {
    const user = app.session.user;
    app.session.user = null;

    try {
      expect(await match()).toBe(Page);
    } finally {
      app.session.user = user;
    }

    expect(routeSet).not.toHaveBeenCalled();
    expect(confirmExit).not.toHaveBeenCalled();
  });

  it('queues the link for the messages page, and replaces the address', async () => {
    await match();

    expect(hide).toHaveBeenCalled();
    expect(routeSet).toHaveBeenCalledWith(app.route('messages'), null, { replace: true });
    expect((await queued()).originalContent).toBe('Hi? there');
  });

  it('takes the member back with their draft when they keep writing', async () => {
    confirmExit.mockResolvedValue(false);

    await match();

    expect(hide).not.toHaveBeenCalled();
    expect(await queued()).toBeUndefined();
    expect(back).toHaveBeenCalled();
    expect(show).toHaveBeenCalled();
  });

  it('touches no draft when the member cannot send messages', async () => {
    app.session.user!.pushAttributes({ canSendAnyMessage: false });

    await match();

    expect(confirmExit).not.toHaveBeenCalled();
    expect(hide).not.toHaveBeenCalled();
    expect(alert).toHaveBeenCalled();
    expect(back).toHaveBeenCalled();
  });

  it('stays in the forum when the link is the page that was loaded', async () => {
    app.session.user!.pushAttributes({ canSendAnyMessage: false });
    app.current = new PageState(null);

    await match();

    expect(back).not.toHaveBeenCalled();
    expect(routeSet).toHaveBeenCalledWith(app.route('messages'), null, { replace: true });
  });

  it('does nothing more once the member has gone elsewhere while asked', async () => {
    confirmExit.mockImplementation(async () => {
      window.history.pushState(null, '', '/elsewhere');
      return true;
    });

    await match();

    expect(hide).not.toHaveBeenCalled();
    expect(await queued()).toBeUndefined();
    expect(routeSet).not.toHaveBeenCalled();
  });
});
