import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../src/forum/app';
import ForumApplication from '../../../src/forum/ForumApplication';
import Application from '../../../src/common/Application';
import PhoneTitleRow from '../../../src/forum/utils/PhoneTitleRow';
import RequestError from '../../../src/common/utils/RequestError';

// The bootstrap stubs `mount`, so keep the real one to set up the home link.
const mount = ForumApplication.prototype.mount;

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

// Jest fails the test if a rejection goes unhandled, which Node reports only
// once the microtask queue has drained.
const settle = () => new Promise((resolve) => setTimeout(resolve, 10));

describe('ForumApplication home link', () => {
  test("clicking it while the user can't be reloaded leaves the error to the request", async () => {
    // Only the home link is under test: the router and the header aren't.
    jest.spyOn(Application.prototype, 'mount').mockImplementation(() => {});
    jest.spyOn(m, 'mount').mockImplementation(() => {});
    jest.spyOn(app.history, 'home').mockImplementation(() => {});

    const homeLink = document.createElement('a');
    homeLink.id = 'home-link';
    document.body.appendChild(homeLink);

    mount.call(app);

    jest.spyOn(app.store, 'find').mockImplementation(() => Promise.reject(new RequestError(0, '', { url: '/api/users/1' } as any, {} as any)));

    homeLink.click();

    expect(app.store.find).toHaveBeenCalledWith('users', '1');

    await settle();
  });
});

describe('ForumApplication phone title row', () => {
  let start: jest.SpiedFunction<PhoneTitleRow['start']>;
  let stop: jest.SpiedFunction<PhoneTitleRow['stop']>;
  let phone: EventTarget & { matches: boolean };

  const mountWith = async (className: string, matches: boolean) => {
    jest.spyOn(Application.prototype, 'mount').mockImplementation(() => {});
    jest.spyOn(m, 'mount').mockImplementation(() => {});
    start = jest.spyOn(PhoneTitleRow.prototype, 'start').mockImplementation(() => {});
    stop = jest.spyOn(PhoneTitleRow.prototype, 'stop').mockImplementation(() => {});

    document.body.innerHTML = `<div id="app" class="${className}"></div>`;
    phone = Object.assign(new EventTarget(), { matches });
    app.drawer = { drawerAvailableMediaQuery: phone } as any;

    mount.call(app);
    await settle();
  };

  const resizeTo = async (matches: boolean) => {
    phone.matches = matches;
    phone.dispatchEvent(new Event('change'));
    await settle();
  };

  test('follows the scrolling only while the screen is a phone', async () => {
    await mountWith('App App--phoneHeaderLogo', false);
    expect(start).not.toHaveBeenCalled();

    await resizeTo(true);
    expect(start).toHaveBeenCalledTimes(1);
    expect(stop).not.toHaveBeenCalled();

    await resizeTo(false);
    expect(stop).toHaveBeenCalledTimes(1);

    await resizeTo(true);
    expect(start).toHaveBeenCalledTimes(2);
  });

  test('is left alone with the navigation in the header', async () => {
    await mountWith('App', true);
    expect(start).not.toHaveBeenCalled();
  });
});
