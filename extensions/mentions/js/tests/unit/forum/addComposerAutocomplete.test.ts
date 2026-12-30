import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import TextEditor from 'flarum/common/components/TextEditor';
import type EditorDriverInterface from 'flarum/common/utils/EditorDriverInterface';
import User from 'flarum/common/models/User';
import { jest } from '@jest/globals';
import m from 'mithril';
import addComposerAutocomplete from '../../../src/forum/addComposerAutocomplete';
import MentionFormats from '../../../src/forum/mentionables/formats/MentionFormats';
import UserMention from '../../../src/forum/mentionables/UserMention';
import PostMention from '../../../src/forum/mentionables/PostMention';
import GroupMention from '../../../src/forum/mentionables/GroupMention';

// Longer than the 250 ms throttle on mention searches, so its trailing call has run.
const AFTER_THROTTLE = 300;

let root: HTMLElement;
let textarea: HTMLTextAreaElement;
let composerState: { editor: EditorDriverInterface | null; coversScreen?: () => boolean };
let resolveSearch: (users: User[]) => void;
let search: jest.SpiedFunction<UserMention['search']>;

const wait = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

// BasicEditorDriver runs the input listeners on both `input` and `keyup` for each keystroke.
function type(value: string) {
  textarea.value = value;
  textarea.setSelectionRange(value.length, value.length);
  textarea.dispatchEvent(new Event('input'));
  textarea.dispatchEvent(new KeyboardEvent('keyup'));
}

const ESCAPE = { key: 'Escape', keyCode: 27, which: 27, bubbles: true, cancelable: true } as KeyboardEventInit;

// Returns whether the keydown was left for the composer's own Escape handler.
function pressEscape(): boolean {
  const keydown = new KeyboardEvent('keydown', ESCAPE);
  textarea.dispatchEvent(keydown);
  textarea.dispatchEvent(new KeyboardEvent('keyup', ESCAPE));

  return !keydown.defaultPrevented;
}

function moveCaretTo(position: number) {
  textarea.setSelectionRange(position, position);
  textarea.dispatchEvent(new MouseEvent('click'));
}

function dropdownText(): string | null {
  const dropdown = root.querySelector<HTMLElement>('.MentionsDropdown');

  return dropdown && dropdown.style.display !== 'none' ? dropdown.textContent : null;
}

function adrian() {
  return new User({ type: 'users', id: '7', attributes: { username: 'adrian', displayName: 'adrian' } }, app.store);
}

// jsdom has no visual viewport.
const viewport = new EventTarget();

beforeAll(() => {
  Object.defineProperty(window, 'visualViewport', { value: viewport });
  bootstrapForum();
  app.boot();
  (app as any).mentionFormats = new MentionFormats();
  addComposerAutocomplete();
  // Only user mentions are exercised: posts and groups need a discussion and a signed-in user.
  for (const Mentionable of [PostMention, GroupMention]) {
    jest.spyOn(Mentionable.prototype, 'enabled').mockReturnValue(false);
    jest.spyOn(Mentionable.prototype, 'search').mockResolvedValue([]);
  }
  // The extension extends TextEditor by path, which applies once its chunk registers it.
  flarum.reg.add('core', 'common/components/TextEditor', TextEditor);
});

beforeEach(async () => {
  search = jest.spyOn(UserMention.prototype, 'search').mockImplementation(() => new Promise((resolve) => (resolveSearch = resolve)));

  root = document.createElement('div');
  document.body.append(root);

  composerState = { editor: null };

  const built = new Promise<void>((resolve) => {
    m.mount(root, {
      view: () => m(TextEditor, { composer: composerState, value: '', onchange: () => {}, onsubmit: () => {}, onTextEditorBuilt: resolve }),
    });
  });

  await built;
  textarea = root.querySelector('textarea')!;
  // Let any throttle call left by the previous test's editor run out.
  await wait(AFTER_THROTTLE);
  search.mockClear();
});

afterEach(() => {
  m.mount(root, null);
  root.remove();
  search.mockRestore();
});

test('shows users found by the search while the mention is still being typed', async () => {
  type('Hi @ad');
  resolveSearch([adrian()]);
  await wait(0);

  expect(dropdownText()).toContain('adrian');
});

test('ignores search results that arrive after the mention was removed', async () => {
  type('Hi @ad');
  type('Hi ');
  resolveSearch([adrian()]);
  await wait(AFTER_THROTTLE);

  expect(dropdownText()).toBeNull();
});

test('does not search again for a mention removed before the throttle ran', async () => {
  type('@a');
  type('@ad');
  type('');
  await wait(AFTER_THROTTLE);

  expect(search.mock.calls.map(([typed]) => typed)).not.toContain('ad');
  expect(dropdownText()).toBeNull();
});

test('ignores search results for a mention the user has since changed', async () => {
  type('Hi @ad');
  const staleSearch = resolveSearch;
  type('Hi @adz');
  staleSearch([adrian()]);
  await wait(0);

  expect(dropdownText()).toBeNull();
});

test('ignores search results for the same query typed at another position', async () => {
  type('Hi @ad');
  const staleSearch = resolveSearch;
  type('Hi @ad @ad');
  staleSearch([adrian()]);
  await wait(0);

  // The store's admin user still matches locally.
  expect(dropdownText()).not.toContain('adrian');
});

test('ignores search results that arrive after the user selected text', async () => {
  type('Hi @ad');
  textarea.setSelectionRange(0, 2);
  textarea.dispatchEvent(new MouseEvent('click'));
  resolveSearch([adrian()]);
  await wait(AFTER_THROTTLE);

  expect(dropdownText()).toBeNull();
});

test('ignores search results that arrive after the editor is removed', async () => {
  type('Hi @ad');
  const staleSearch = resolveSearch;
  const dropdownContainer = root.querySelector('.ComposerBody-mentionsDropdownContainer')!;
  m.mount(root, null);
  staleSearch([adrian()]);
  await wait(AFTER_THROTTLE);

  expect(dropdownContainer.textContent).not.toContain('adrian');
});

test('ignores search results for a mention the user has since left for another', async () => {
  type('Hi @ad');
  const staleSearch = resolveSearch;
  type('Hi @ad @xy');
  staleSearch([adrian()]);
  await wait(0);

  expect(dropdownText()).toBeNull();
});

test('Escape closes the dropdown, and keyup does not reopen it', async () => {
  type('Hi @ad');
  resolveSearch([adrian()]);
  await wait(0);
  expect(dropdownText()).toContain('adrian');

  expect(pressEscape()).toBe(false);
  expect(dropdownText()).toBeNull();
});

test('a second Escape is left for the composer', () => {
  type('Hi @ad');
  pressEscape();

  expect(pressEscape()).toBe(true);
});

test('opens the dropdown for another mention after one is dismissed', () => {
  type('Hi @ad @ad');
  pressEscape();
  moveCaretTo('Hi @ad'.length);

  expect(dropdownText()).toContain('Admin');
});

test('keeps every dismissed mention closed until the text changes', async () => {
  type('Hi @ad @ad');
  pressEscape();
  moveCaretTo('Hi @ad'.length);
  pressEscape();
  moveCaretTo('Hi @ad @ad'.length);
  await wait(AFTER_THROTTLE);

  expect(dropdownText()).toBeNull();
});

test('ignores search results that arrive after Escape', async () => {
  type('Hi @ad');
  pressEscape();
  resolveSearch([adrian()]);
  await wait(AFTER_THROTTLE);

  expect(dropdownText()).toBeNull();
});

test('ignores search results that arrive while Escape is held down', async () => {
  type('Hi @ad');
  textarea.dispatchEvent(new KeyboardEvent('keydown', ESCAPE));
  resolveSearch([adrian()]);
  await wait(0);

  expect(dropdownText()).toBeNull();
});

test('keeps the dropdown closed when the caret moves within the dismissed mention', async () => {
  type('Hi @ad');
  pressEscape();
  moveCaretTo('Hi @a'.length);
  await wait(AFTER_THROTTLE);

  expect(dropdownText()).toBeNull();
});

test('keeps the dropdown closed when the caret leaves the dismissed mention and comes back', async () => {
  type('Hi @ad');
  pressEscape();
  moveCaretTo(1);
  moveCaretTo('Hi @ad'.length);
  await wait(AFTER_THROTTLE);

  expect(dropdownText()).toBeNull();
});

test('reopens the dropdown once the dismissed mention changes', async () => {
  type('Hi @ad');
  pressEscape();
  type('Hi @adr');
  // The search for `adr` is the throttle's trailing call.
  await wait(AFTER_THROTTLE);
  resolveSearch([adrian()]);
  await wait(0);

  expect(dropdownText()).toContain('adrian');
});

describe('a composer that covers the screen', () => {
  // jsdom has no layout: the header ends 4px above an editor of 300px, and the list is 200px tall.
  let tops: Record<string, number>;
  let composer: HTMLElement;
  let style: HTMLElement;
  let layout: Array<{ mockRestore: () => void }>;

  beforeEach(() => {
    tops = { 'Composer-content': 186, editor: 190 };
    style = document.createElement('style');
    style.textContent = '.MentionsDropdown { height: 200px; }';
    document.head.append(style);

    composer = document.createElement('div');
    composer.className = 'Composer';
    composer.innerHTML = '<div class="Composer-content"></div>';
    root.replaceWith(composer);
    composer.firstElementChild!.append(root);
    root.className = 'editor';
    root.style.position = 'relative';
    root.style.height = '300px';
    composerState.coversScreen = () => true;

    layout = [
      jest.spyOn(HTMLElement.prototype, 'offsetParent', 'get').mockReturnValue(root),
      jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{}] as unknown as DOMRectList),
      jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
        return { top: tops[this.classList[0]] ?? 0, left: 0 } as DOMRect;
      }),
    ];
  });

  afterEach(() => {
    layout.forEach((mock) => mock.mockRestore());
    style.remove();
    composer.replaceWith(root);
  });

  test.each([
    ['below the caret, scrolling, when there is more room there', 120, 135, '165px'],
    ['above the caret, scrolling, when there is more room there', 180, -4, '169px'],
  ])('puts the suggestions %s', async (_, caret, top, maxHeight) => {
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockReturnValue({ top: caret, left: 0 });

    type('Hi @ad');
    resolveSearch([adrian()]);
    await wait(0);

    const dropdown = root.querySelector<HTMLElement>('.MentionsDropdown')!;
    expect(dropdown.style.top).toBe(`${top}px`);
    expect(dropdown.style.maxHeight).toBe(maxHeight);
  });

  test('starts the suggestions at the top of the content, over its header, when there is too little room beside the caret', async () => {
    tops['ComposerBody-header'] = 186;
    composer.firstElementChild!.insertAdjacentHTML('afterbegin', '<ul class="ComposerBody-header" style="height: 44px"></ul>');
    root.style.height = '60px';
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockReturnValue({ top: 20, left: 0 });

    type('Hi @ad');
    resolveSearch([adrian()]);
    await wait(0);

    const dropdown = root.querySelector<HTMLElement>('.MentionsDropdown')!;
    expect(dropdown.style.top).toBe('-4px');
    expect(dropdown.style.maxHeight).toBe('90px');
  });

  test('puts the suggestions below the line the text has wrapped onto', async () => {
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockImplementation((position) => ({ top: position === 6 ? 41 : 20, left: 0 }));

    type('Hi @ad');
    resolveSearch([adrian()]);
    await wait(0);

    expect(root.querySelector<HTMLElement>('.MentionsDropdown')!.style.top).toBe('56px');
  });

  test('places the open suggestions again when a soft keyboard resizes the editor', async () => {
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockReturnValue({ top: 20, left: 0 });
    type('Hi @ad');
    resolveSearch([adrian()]);
    await wait(0);

    const dropdown = root.querySelector<HTMLElement>('.MentionsDropdown')!;
    expect(dropdown.style.maxHeight).toBe('');

    root.style.height = '180px';
    viewport.dispatchEvent(new Event('resize'));
    await new Promise(requestAnimationFrame);

    expect(dropdown.style.maxHeight).toBe('145px');
  });
});

test('keeps the scroll position when an arrow key is released', async () => {
  type('Hi @ad');
  resolveSearch([adrian()]);
  await wait(0);
  const dropdown = root.querySelector<HTMLElement>('.MentionsDropdown')!;
  textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', keyCode: 40, which: 40 } as KeyboardEventInit));
  dropdown.scrollTop = 60;
  textarea.dispatchEvent(new KeyboardEvent('keyup', { key: 'ArrowDown' }));

  expect(dropdown.scrollTop).toBe(60);
});
