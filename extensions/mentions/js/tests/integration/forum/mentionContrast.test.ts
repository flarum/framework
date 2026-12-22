import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import app from 'flarum/forum/app';
import AbstractPost from 'flarum/forum/components/AbstractPost';
import Comment from 'flarum/forum/components/Comment';
import CommentPost from 'flarum/forum/components/CommentPost';
import ComposerPostPreview from 'flarum/forum/components/ComposerPostPreview';
import Component from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import { jest } from '@jest/globals';
import addMentionContrast from '../../../src/forum/addMentionContrast';

const tag = (color: string) => `<p><a class="TagMention TagMention--colored" style="--color:${color}">Tag</a></p>`;
const group = (color: string) => `<p><span class="GroupMention GroupMention--colored" style="--color:${color}">@Mods</span></p>`;

let root: HTMLElement;
let content: string;

beforeAll(() => {
  bootstrapForum();
  app.boot();
  addMentionContrast();
});

beforeEach(() => {
  jest.useFakeTimers();
  root = document.createElement('div');
  document.body.append(root);

  (window as any).s9e = {
    TextFormatter: {
      preview: (text: string, element: HTMLElement) => {
        element.innerHTML = text;
      },
    },
  };
});

afterEach(() => {
  m.mount(root, null);
  root.remove();
  delete (window as any).s9e;
  jest.useRealTimers();
});

const classes = () => Array.from(root.querySelectorAll('.TagMention, .GroupMention')).map((e) => e.className.match(/text-contrast--\w+/g)?.join(' '));

describe('contrast of coloured mentions', () => {
  test('in a post, and again once its content changes', () => {
    const post = app.store.pushPayload<any>({
      data: {
        type: 'posts',
        id: '1',
        attributes: { contentType: 'comment', number: 1, contentHtml: tag('#ffffff') + group('#000000'), createdAt: '2024-01-01T00:00:00Z' },
        relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
      },
      included: [{ type: 'discussions', id: '1', attributes: { title: 'Mentions', slug: '1-mentions' } }],
    });

    m.mount(root, { view: () => m(CommentPost as any, { post }) });
    expect(classes()).toEqual(['text-contrast--dark', 'text-contrast--light']);

    post.pushAttributes({ contentHtml: tag('#000000') + group('#ffffff') });
    post.freshness = new Date(post.freshness.getTime() + 1000);
    m.redraw.sync();
    expect(classes()).toEqual(['text-contrast--light', 'text-contrast--dark']);
  });

  test('in other kinds of post, such as private messages', () => {
    class Message extends AbstractPost<any> {
      user = () => null;
      controls = () => [];
      freshness = () => new Date(0);
      createdByStarter = () => false;
      content = () => [m(Comment as any, { headerItems: new ItemList(), contentHtml: tag('#000000') })];
    }

    m.mount(root, { view: () => m(Message as any) });
    expect(classes()).toEqual(['text-contrast--light']);
  });

  test('in the composer preview, as it is typed', () => {
    const composer = { isVisible: () => true, fields: { content: () => content } };

    content = tag('#ffffff');
    m.mount(root, { view: () => m(ComposerPostPreview as any, { composer }) });
    expect(classes()).toEqual(['text-contrast--dark']);

    content = tag('#ffffff') + group('#000000');
    jest.advanceTimersByTime(50);
    expect(classes()).toEqual(['text-contrast--dark', 'text-contrast--light']);
  });

  test('in the copies of a reported message', () => {
    class MessageFlagModal extends Component<{ html: string }> {
      view() {
        return m('div', m.trust(this.attrs.html));
      }
    }
    // The registry is emptied before each test, and the queued hooks with it.
    addMentionContrast();
    flarum.reg.add('flarum-messages', 'forum/components/MessageFlagModal', MessageFlagModal);

    let html = tag('#ffffff');
    m.mount(root, { view: () => m(MessageFlagModal, { html }) });
    expect(classes()).toEqual(['text-contrast--dark']);

    html = tag('#000000');
    m.redraw.sync();
    expect(classes()).toEqual(['text-contrast--light']);
  });
});
