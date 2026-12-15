import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import NotificationList from '../../../../src/forum/components/NotificationList';
import NotificationListState from '../../../../src/forum/states/NotificationListState';
import type Notification from '../../../../src/common/models/Notification';
import NotificationComponent from '../../../../src/forum/components/Notification';
import { makeDiscussion, makeUser } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  app.forum.pushAttributes({ title: 'Test forum' });
});

const mounted: HTMLElement[] = [];

beforeEach(() => {
  app.store.data = {};
});

afterEach(() => {
  app.notificationGroups = {};
  ['acmeOne', 'acmeTwo', 'acmeThree'].forEach((type) => delete app.notificationComponents[type]);
});

class AcmeNotification extends NotificationComponent {
  icon() {
    return 'fas fa-star';
  }

  content() {
    return 'Acme';
  }

  excerpt() {
    return null;
  }

  href() {
    return '';
  }
}

function renderAcmeNotifications() {
  ['acmeOne', 'acmeTwo', 'acmeThree'].forEach((type) => (app.notificationComponents[type] = AcmeNotification));
}

afterEach(() => {
  // Unmounting runs `onremove`, which detaches the list's window scroll listener.
  mounted.splice(0).forEach((root) => {
    m.mount(root, null);
    root.remove();
  });
});

/**
 * Stands in for the API: each page load waits on a promise the test settles,
 * so a test can look at the list while a page is still on its way.
 */
class TestState extends NotificationListState {
  public requests: Array<{ page: number; resolve: (items: Notification[], hasNext: boolean) => void }> = [];

  protected loadPage(page = 1): Promise<any> {
    return new Promise((resolve) => {
      this.requests.push({
        page,
        resolve: (items, hasNext) =>
          resolve(Object.assign(items.slice(), { payload: { links: hasNext ? { next: '/api/notifications' } : {}, meta: {} } })),
      });
    });
  }
}

/**
 * Mount into the real document rather than through mithril-query: the list's
 * scroll handling reads computed styles, which need real elements.
 */
function mount(state: NotificationListState): HTMLElement {
  const root = document.createElement('div');
  document.body.appendChild(root);
  mounted.push(root);

  m.mount(root, { view: () => m(NotificationList, { state }) });

  return root;
}

function pushNotification(id: string, discussionAttributes: Record<string, unknown> = {}): Notification {
  app.store.pushObject(makeDiscussion({ id, attributes: discussionAttributes }));

  return app.store.pushObject<Notification>({
    type: 'notifications',
    id,
    attributes: { contentType: 'discussionRenamed', content: { postNumber: 1 }, isRead: false, createdAt: new Date().toISOString() },
    relationships: { subject: { data: { type: 'discussions', id } } },
  })!;
}

function pushUserNotification(id: string, contentType: string): Notification {
  app.store.pushObject(makeUser({ id }));

  return app.store.pushObject<Notification>({
    type: 'notifications',
    id,
    attributes: { contentType, content: null, isRead: false, createdAt: new Date().toISOString() },
    relationships: { subject: { data: { type: 'users', id } } },
  })!;
}

async function mountWith(items: Notification[]): Promise<HTMLElement> {
  const state = new TestState();

  const firstPage = state.loadNext();
  state.requests[0].resolve(items, false);
  await firstPage;

  return mount(state);
}

/**
 * Each group header's markup, with link targets reduced to the route path
 * (the test environment routes by hash, which prefixes every href with `#!`).
 */
function rowsPerGroup(list: HTMLElement): number[] {
  return Array.from(list.querySelectorAll('.HeaderListGroup')).map((group) => group.querySelectorAll('.Notification').length);
}

function headers(list: HTMLElement): string[] {
  return Array.from(list.querySelectorAll('.HeaderListGroup-header')).map((header) => header.innerHTML.replace(/href="#!/g, 'href="'));
}

function discussionHeader(id: string): string {
  return `<a href="${app.route.discussion(app.store.getById('discussions', id)!)}"><span>Discussion 1</span></a>`;
}

describe('NotificationList', () => {
  test('renders the loaded notifications', async () => {
    const state = new TestState();

    const firstPage = state.loadNext();
    state.requests[0].resolve([pushNotification('1'), pushNotification('2')], true);
    await firstPage;

    const list = mount(state);

    expect(list.querySelectorAll('.Notification')).toHaveLength(2);
  });

  test('shows only a loading indicator while the first page loads', () => {
    const state = new TestState();

    state.loadNext();

    const list = mount(state);

    expect(list.querySelector('.LoadingIndicator')).not.toBeNull();
    expect(list.querySelector('.HeaderList-empty')).toBeNull();
  });

  test('scrolling to the end of the list requests the next page', async () => {
    const state = new TestState();

    const firstPage = state.loadNext();
    state.requests[0].resolve([pushNotification('1'), pushNotification('2')], true);
    await firstPage;

    mount(state);
    window.dispatchEvent(new Event('scroll'));

    expect(state.requests.map((request) => request.page)).toEqual([1, 2]);
  });

  test('does not request another page once the last one has loaded', async () => {
    const state = new TestState();

    const firstPage = state.loadNext();
    state.requests[0].resolve([pushNotification('1'), pushNotification('2')], false);
    await firstPage;

    mount(state);
    window.dispatchEvent(new Event('scroll'));

    expect(state.requests.map((request) => request.page)).toEqual([1]);
  });

  test('keeps the loaded notifications on screen while the next page loads', async () => {
    const state = new TestState();

    const firstPage = state.loadNext();
    state.requests[0].resolve([pushNotification('1'), pushNotification('2')], true);
    await firstPage;

    state.loadNext();

    const list = mount(state);

    expect(list.querySelectorAll('.Notification')).toHaveLength(2);
    expect(list.querySelector('.LoadingIndicator')).not.toBeNull();
  });

  test('groups notifications by discussion, with a linked title as the header', async () => {
    const list = await mountWith([pushNotification('1'), pushNotification('2')]);

    expect(headers(list)).toEqual([discussionHeader('1'), discussionHeader('2')]);
  });

  test('a discussion header shows the discussion badges inside the link, before the title', async () => {
    const list = await mountWith([pushNotification('1', { hiddenAt: new Date().toISOString() })]);
    const link = list.querySelector('.HeaderListGroup-header > a')!;

    expect(Array.from(link.children).map((child) => child.tagName)).toEqual(['UL', 'SPAN']);
    expect(link.querySelector('ul.HeaderListGroup-badges.badges .Badge--hidden')).not.toBeNull();
    expect(link.querySelector('span')!.textContent).toBe('Discussion 1');
  });

  test('puts notifications unrelated to a discussion in one group headed by the forum title', async () => {
    const list = await mountWith([pushUserNotification('1', 'acmeOne'), pushUserNotification('2', 'acmeTwo')]);

    expect(headers(list)).toEqual(['Test forum']);
  });

  test('a registered group gives a notification type its own linked header', async () => {
    app.notificationGroups.acmeOne = () => ({ key: 'acme', label: 'Achievements', href: app.route('settings') });

    const list = await mountWith([pushUserNotification('1', 'acmeOne'), pushUserNotification('2', 'acmeTwo')]);

    expect(headers(list)).toEqual([`<a href="${app.route('settings')}"><span>Achievements</span></a>`, 'Test forum']);
  });

  test('a registered group can link outside the forum', async () => {
    app.notificationGroups.acmeOne = () => ({ key: 'acme', label: 'Elsewhere', href: 'https://example.com/achievements' });

    const list = await mountWith([pushUserNotification('1', 'acmeOne')]);

    expect(list.querySelector('.HeaderListGroup-header a')!.getAttribute('href')).toBe('https://example.com/achievements');
  });

  test('a registered group without a link has a plain header', async () => {
    app.notificationGroups.acmeOne = () => ({ key: 'acme', label: 'Achievements' });

    const list = await mountWith([pushUserNotification('1', 'acmeOne')]);

    expect(headers(list)).toEqual(['Achievements']);
  });

  test('notification types that return the same key share a group', async () => {
    app.notificationGroups.acmeOne = () => ({ key: 'acme', label: 'Achievements' });
    app.notificationGroups.acmeTwo = () => ({ key: 'acme', label: 'Achievements' });
    renderAcmeNotifications();

    const list = await mountWith([
      pushUserNotification('1', 'acmeOne'),
      pushUserNotification('2', 'acmeThree'),
      pushUserNotification('3', 'acmeTwo'),
    ]);

    expect(headers(list)).toEqual(['Achievements', 'Test forum']);
    expect(rowsPerGroup(list)).toEqual([2, 1]);
  });

  test('a registered group cannot merge with a discussion group or the forum title group', async () => {
    app.notificationGroups.acmeOne = () => ({ key: 'discussion:1', label: 'One' });
    app.notificationGroups.acmeTwo = () => ({ key: 'neutral', label: 'Zero' });

    const list = await mountWith([
      pushNotification('1'),
      pushUserNotification('2', 'acmeOne'),
      pushUserNotification('3', 'acmeTwo'),
      pushUserNotification('4', 'acmeThree'),
    ]);

    expect(headers(list)).toEqual([discussionHeader('1'), 'One', 'Zero', 'Test forum']);
  });

  test('a notification falls back to the default grouping when its group resolves to nothing', async () => {
    app.notificationGroups.discussionRenamed = (notification) => (notification.id() === '2' ? { key: 'acme', label: 'Achievements' } : null);

    const list = await mountWith([pushNotification('1'), pushNotification('2')]);

    expect(headers(list)).toEqual([discussionHeader('1'), 'Achievements']);
  });

  test('a registered group header can show badges', async () => {
    app.notificationGroups.acmeOne = () => ({ key: 'acme', label: 'Achievements', badges: [m('span', { className: 'AcmeBadge' })] });

    const list = await mountWith([pushUserNotification('1', 'acmeOne')]);

    expect(list.querySelector('.HeaderListGroup-header .HeaderListGroup-badges .AcmeBadge')).not.toBeNull();
  });
});
