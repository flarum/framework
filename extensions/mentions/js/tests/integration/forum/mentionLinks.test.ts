import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import app from 'flarum/forum/app';
import CommentPost from 'flarum/forum/components/CommentPost';
import { jest } from '@jest/globals';
import addPostMentionPreviews from '../../../src/forum/addPostMentionPreviews';
import pushPost from './pushPost';

let root: HTMLElement;
let setRoute: jest.SpiedFunction<typeof m.route.set>;

beforeAll(() => {
  bootstrapForum();
  app.boot();
  addPostMentionPreviews();
});

beforeEach(() => {
  setRoute = jest.spyOn(m.route, 'set').mockImplementation(() => {});
  root = document.createElement('div');
  document.body.append(root);
});

afterEach(() => {
  m.mount(root, null);
  root.remove();
  setRoute.mockRestore();
});

function click(mention: string): MouseEvent {
  const post = pushPost(`<p>${mention}</p>`);

  m.mount(root, { view: () => m(CommentPost, { post }) });

  const event = new MouseEvent('click', { bubbles: true, cancelable: true });
  root.querySelector('.Post-body a')!.dispatchEvent(event);

  return event;
}

describe('clicking a mention in a post', () => {
  test.each(['UserMention', 'PostMention', 'TagMention'])('%s goes to its page without a reload', (type) => {
    const event = click(`<a class="${type}" href="/somewhere">mention</a>`);

    expect(setRoute).toHaveBeenCalledWith('/somewhere');
    expect(event.defaultPrevented).toBe(true);
  });

  test('a mention with target="_self" goes to its page without a reload', () => {
    const event = click('<a class="UserMention" target="_self" href="/somewhere">mention</a>');

    expect(setRoute).toHaveBeenCalledWith('/somewhere');
    expect(event.defaultPrevented).toBe(true);
  });

  test.each(['UserMention', 'PostMention', 'TagMention'])('%s meant for another tab is left to the browser', (type) => {
    const event = click(`<a class="${type}" target="_blank" href="/somewhere">mention</a>`);

    expect(setRoute).not.toHaveBeenCalled();
    expect(event.defaultPrevented).toBe(false);
  });
});
