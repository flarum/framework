import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { makeUser } from '@flarum/jest-config/factory';
import m from 'mithril';
import app from 'flarum/forum/app';
import CommentPost from 'flarum/forum/components/CommentPost';
import { jest } from '@jest/globals';
import addUserMentionCards from '../../../src/forum/addUserMentionCards';
import pushPost from './pushPost';

const mention = (id: string) => `<p><a class="UserMention" data-id="${id}" href="/u/${id}">@user${id}</a></p>`;
const payload = (id: string) => ({
  ...makeUser({ id, attributes: { id, username: `user${id}`, displayName: `User ${id}` } }),
  relationships: { groups: { data: [] } },
});

let root: HTMLElement;
let request: jest.SpiedFunction<typeof app.request>;

beforeAll(() => {
  bootstrapForum();
  app.boot();
  addUserMentionCards();
});

beforeEach(() => {
  jest.useFakeTimers();
  request = jest.spyOn(app, 'request').mockRejectedValue(new Error('Unexpected request'));
  root = document.createElement('div');
  document.body.append(root);
});

afterEach(() => {
  leave();
  m.mount(root, null);
  root.remove();
  request.mockRestore();
  jest.useRealTimers();
});

function showPost(contentHtml: string) {
  const post = pushPost(contentHtml);
  post.freshness = new Date();
  m.mount(root, { view: () => m(CommentPost, { post }) });

  return post;
}

function point(type: string, element: Element | null, pointerType = 'mouse') {
  const event = new MouseEvent(type, { bubbles: true });
  Object.defineProperty(event, 'pointerType', { value: pointerType });
  element?.dispatchEvent(event);
}

const mentionElement = (id?: string) => root.querySelector(id ? `.UserMention[data-id="${id}"]` : '.UserMention');
const card = () => document.querySelector('.UserMentionCard');

async function hover(pointerType?: string) {
  point('pointerover', mentionElement(), pointerType);
  await jest.advanceTimersByTimeAsync(500);
}

function leave() {
  point('pointerout', mentionElement() ?? card());
  jest.advanceTimersByTime(250);
}

describe('hovering over a mention of a user', () => {
  test('shows the card of a user in the store without a request', async () => {
    app.store.pushObject(payload('10'));
    showPost(mention('10'));

    point('pointerover', mentionElement());
    jest.advanceTimersByTime(499);
    expect(card()).toBeNull();

    jest.advanceTimersByTime(1);
    expect(card()?.textContent).toContain('User 10');
    expect(request).not.toHaveBeenCalled();

    leave();
    expect(card()).toBeNull();
  });

  test('keeps the card while the pointer is on it', async () => {
    app.store.pushObject(payload('10'));
    showPost(mention('10'));
    await hover();

    point('pointerout', mentionElement());
    point('pointerover', card());
    jest.advanceTimersByTime(1000);
    expect(card()).not.toBeNull();

    point('pointerout', card());
    jest.advanceTimersByTime(250);
    expect(card()).toBeNull();
  });

  test('requests a user missing from the store once', async () => {
    request.mockResolvedValue({ data: payload('11') });
    showPost(mention('11'));

    await hover();
    m.redraw.sync();
    expect(card()?.textContent).toContain('User 11');

    leave();
    await hover();
    expect(request).toHaveBeenCalledTimes(1);
    expect(request.mock.calls[0][0].url).toMatch(/\/users\/11$/);
  });

  test('shows nothing when the request fails, and tries again on the next hover', async () => {
    showPost(mention('12'));

    await hover();
    expect(card()).toBeNull();

    leave();
    request.mockResolvedValue({ data: payload('12') });
    await hover();
    m.redraw.sync();
    expect(card()?.textContent).toContain('User 12');
  });

  test('shows nothing for a deleted user', async () => {
    showPost('<p><span class="UserMention UserMention--deleted">@[deleted]</span></p>');

    await hover();
    expect(card()).toBeNull();
    expect(request).not.toHaveBeenCalled();
  });

  test('leaves a tap to the link', async () => {
    app.store.pushObject(payload('10'));
    showPost(mention('10'));

    await hover('touch');
    expect(card()).toBeNull();
  });

  test('waits for the groups of a user who came without them', async () => {
    const { relationships, ...withoutGroups } = payload('13');
    let respond!: (value: unknown) => void;
    app.store.pushObject(withoutGroups);
    showPost(mention('13'));

    await hover();
    m.redraw.sync();
    expect(request).toHaveBeenCalledTimes(1);
    expect(card()).toBeNull();
    leave();

    request.mockReturnValue(new Promise((resolve) => (respond = resolve)) as any);
    await hover();
    m.redraw.sync();
    expect(card()).toBeNull();

    respond({ data: payload('13') });
    await jest.advanceTimersByTimeAsync(0);
    m.redraw.sync();
    expect(card()?.textContent).toContain('User 13');
  });

  test('keeps the same card when the pointer returns to its mention', async () => {
    app.store.pushObject(payload('10'));
    showPost(mention('10'));
    await hover();
    const shown = card();

    point('pointerout', mentionElement());
    point('pointerover', shown);
    point('pointerout', shown);
    await hover();
    expect(card()).toBe(shown);
  });

  test('drops the card of the mention the pointer came from', async () => {
    let respond!: (value: unknown) => void;
    request.mockReturnValue(new Promise((resolve) => (respond = resolve)) as any);
    app.store.pushObject(payload('10'));
    showPost(mention('14') + mention('10'));

    await hover();
    point('pointerout', mentionElement('14'));
    point('pointerover', mentionElement('10'));
    respond({ data: payload('14') });
    await jest.advanceTimersByTimeAsync(499);
    m.redraw.sync();
    expect(card()).toBeNull();

    await jest.advanceTimersByTimeAsync(1);
    expect(card()?.textContent).toContain('User 10');

    point('pointerout', mentionElement('10'));
    point('pointerover', mentionElement('14'));
    expect(card()).toBeNull();
  });

  test('closes on Escape, and leaves the key alone without a card', async () => {
    const onkeydown = jest.fn();
    document.body.addEventListener('keydown', onkeydown);
    const escape = () => root.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    app.store.pushObject(payload('10'));
    showPost(mention('10'));
    await hover();

    escape();
    expect(card()).toBeNull();
    expect(onkeydown).not.toHaveBeenCalled();

    escape();
    expect(onkeydown).toHaveBeenCalledTimes(1);
    document.body.removeEventListener('keydown', onkeydown);
  });

  test('leaves the card of the post author closed', async () => {
    app.store.pushObject(payload('10'));
    const author = app.store.pushObject(payload('15'));
    const post = showPost(mention('10'));
    post.pushData({ relationships: { user: { data: { type: 'users', id: '15' } } } });
    m.redraw.sync();
    expect(post.user()).toBe(author);

    const mouseover = async (element: Element) => {
      element.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
      await jest.advanceTimersByTimeAsync(500);
      m.redraw.sync();
    };

    await hover();
    await mouseover(card()!.querySelector('.UserCard')!);
    expect(root.querySelector('.UserCard')).toBeNull();

    await mouseover(root.querySelector('.PostUser-name a')!);
    expect(root.querySelector('.UserCard')).not.toBeNull();
  });

  test('shows nothing in a preview of the composer', async () => {
    app.store.pushObject(payload('10'));
    showPost(mention('10'));
    root.querySelector('.CommentPost')!.classList.add('editing');

    await hover();
    expect(card()).toBeNull();
  });

  test('removes the card when the post is redrawn', async () => {
    app.store.pushObject(payload('10'));
    const post = showPost(mention('10'));

    await hover();
    expect(card()).not.toBeNull();

    post.pushAttributes({ contentHtml: '<p>Edited</p>' });
    post.freshness = new Date(post.freshness.getTime() + 1000);
    m.redraw.sync();
    expect(card()).toBeNull();
  });

  test('removes the card when the post is removed', async () => {
    app.store.pushObject(payload('10'));
    showPost(mention('10'));

    await hover();
    expect(card()).not.toBeNull();

    m.mount(root, null);
    m.redraw.sync();
    expect(card()).toBeNull();
  });
});

describe('the place of the card', () => {
  const rect = (left: number, top: number, width: number, height: number) => new DOMRect(left, top, width, height);
  let rects: Record<string, DOMRect>;
  let header: HTMLElement;

  beforeEach(() => {
    header = document.createElement('div');
    header.id = 'header';
    header.style.position = 'fixed';
    document.body.append(header);

    jest.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(1440);
    jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
      const selector = Object.keys(rects).find((selector) => this.matches(selector));

      return selector ? rects[selector] : rect(0, 0, 0, 0);
    });
  });

  afterEach(() => {
    header.remove();
    root.removeAttribute('style');
    jest.restoreAllMocks();
  });

  test.each([
    ['above the mention', 'ltr', rect(140, 300, 860, 400), rect(300, 400, 60, 20), { left: 300, top: 250 }],
    ['under a mention close to the header', 'ltr', rect(140, 60, 860, 400), rect(300, 90, 60, 20), { left: 300, top: 110 }],
    ['within a wide post', 'ltr', rect(140, 300, 860, 400), rect(900, 400, 60, 20), { left: 500, top: 250 }],
    ['within a wide post, right to left', 'rtl', rect(140, 300, 860, 400), rect(200, 400, 60, 20), { left: 140, top: 250 }],
    ['past a narrow post', 'ltr', rect(500, 300, 245, 400), rect(520, 400, 60, 20), { left: 500, top: 250 }],
    ['past a narrow post, right to left', 'rtl', rect(700, 300, 245, 400), rect(800, 400, 60, 20), { left: 445, top: 250 }],
    ['within the window', 'ltr', rect(1190, 300, 245, 400), rect(1200, 400, 60, 20), { left: 930, top: 250 }],
    ['within the window, right to left', 'rtl', rect(5, 300, 245, 400), rect(100, 400, 60, 20), { left: 10, top: 250 }],
  ])('is %s', async (_, direction, post, link, expected) => {
    rects = { '#header': rect(0, 0, 1440, 52), '.Post-body': post, '.UserMention': link, '.UserMentionCard': rect(0, 0, 500, 150) };
    root.style.direction = direction;
    const offset = jest.spyOn($.fn, 'offset');
    app.store.pushObject(payload('10'));
    showPost(mention('10'));

    await hover();
    expect(offset).toHaveBeenCalledWith(expected);
  });
});
