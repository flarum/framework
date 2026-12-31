import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/forum';
import TextEditor from '../../../../src/common/components/TextEditor';
import type EditorDriverInterface from '../../../../src/common/utils/EditorDriverInterface';

// jsdom has no visual viewport.
const viewport = new EventTarget();

let composer: { editor: EditorDriverInterface | null; coversScreen?: () => boolean };
let content: HTMLElement;
let root: HTMLElement;
let dropdown: HTMLElement;
let editor: TextEditor;
// jsdom has no layout: the composer's content starts 4px above an editor of 300px, and the dropdown is 200px tall.
let tops: Record<string, number>;

const caretAt = (top: number, left = 0) => jest.spyOn(composer.editor!, 'getCaretCoordinates').mockReturnValue({ top, left });

function addHeader() {
  tops['ComposerBody-header'] = 186;
  content.insertAdjacentHTML('afterbegin', '<ul class="ComposerBody-header" style="height: 44px"></ul>');
}

async function resizeViewport() {
  viewport.dispatchEvent(new Event('resize'));
  await new Promise(requestAnimationFrame);
}

beforeAll(() => {
  Object.defineProperty(window, 'visualViewport', { value: viewport });
  bootstrapForum();
  app.boot();
});

beforeEach(async () => {
  tops = { 'Composer-content': 186, editor: 190 };
  composer = { editor: null, coversScreen: () => true };
  document.body.innerHTML = '<div class="Composer-content"><div class="editor" style="position: relative; height: 300px; width: 400px"></div></div>';
  content = document.querySelector('.Composer-content')!;
  root = document.querySelector('.editor')!;

  await new Promise<void>((resolve) => {
    m.mount(root, {
      view: () =>
        m(TextEditor as any, {
          composer,
          value: '',
          oncreate: (vnode: any) => (editor = vnode.state),
          onTextEditorBuilt: resolve,
        }),
    });
  });

  dropdown = document.createElement('ul');
  dropdown.style.cssText = 'height: 200px; width: 100px; padding: 0; display: none';
  root.querySelector('.TextEditor-editorContainer')!.append(dropdown);

  jest.spyOn(HTMLElement.prototype, 'offsetParent', 'get').mockReturnValue(root);
  jest.spyOn(Element.prototype, 'getClientRects').mockImplementation(function (this: Element) {
    return ((this as HTMLElement).style.display === 'none' ? [] : [{}]) as unknown as DOMRectList;
  });
  jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
    return { top: tops[this.classList[0]] ?? 0, left: 0 } as DOMRect;
  });
});

afterEach(() => {
  jest.restoreAllMocks();
  m.mount(root, null);
  document.body.innerHTML = '';
});

describe('TextEditor dropdowns', () => {
  it.each([
    ['below the caret at its full height when it fits', 20, 35, ''],
    ['below the caret, scrolling, when there is more room there', 120, 135, '165px'],
    ['above the caret, scrolling, when there is more room there', 180, -4, '169px'],
    ['above the caret at its full height when it fits', 280, 65, ''],
  ])('puts a dropdown %s', (_, caret, top, maxHeight) => {
    caretAt(caret);
    editor.placeDropdown(dropdown, 3, 7);

    expect(dropdown.style.display).not.toBe('none');
    expect(dropdown.style.top).toBe(`${top}px`);
    expect(dropdown.style.maxHeight).toBe(maxHeight);
  });

  it('leaves the height alone in a composer that does not cover the screen', () => {
    delete composer.coversScreen;
    caretAt(180);
    editor.placeDropdown(dropdown, 3, 7);

    expect(dropdown.style.top).toBe('-35px');
    expect(dropdown.style.maxHeight).toBe('');
  });

  it('keeps a dropdown inside the end of the editor', () => {
    caretAt(20, 350);
    editor.placeDropdown(dropdown, 3, 7);

    expect(dropdown.style.left).toBe('300px');
  });

  it('puts a dropdown below the line its text has wrapped onto', () => {
    jest.spyOn(composer.editor!, 'getCaretCoordinates').mockImplementation((position) => ({ top: position === 7 ? 41 : 20, left: 0 }));
    editor.placeDropdown(dropdown, 3, 7);

    expect(dropdown.style.top).toBe('56px');
  });

  it('keeps a dropdown below a header that is inside the scrolling content', () => {
    addHeader();
    caretAt(200);
    editor.placeDropdown(dropdown, 3, 7);

    expect(dropdown.style.top).toBe('40px');
    expect(dropdown.style.maxHeight).toBe('145px');
  });

  it('covers the header when there is too little room beside the caret, down to the least height', () => {
    addHeader();
    root.style.height = '60px';
    caretAt(20);
    editor.placeDropdown(dropdown, 3, 7, 120);

    expect(dropdown.style.top).toBe('-4px');
    expect(dropdown.style.maxHeight).toBe('120px');
  });

  it('keeps a dropdown inside the editor when the caret is below what a soft keyboard has left of it', () => {
    caretAt(500);
    editor.placeDropdown(dropdown, 3, 7);

    expect(dropdown.style.top).toBe('65px');
  });

  it('places a dropdown again when a soft keyboard resizes the editor, keeping its scroll position', async () => {
    caretAt(20);
    editor.placeDropdown(dropdown, 3, 7);
    dropdown.scrollTop = 60;
    root.style.height = '180px';
    await resizeViewport();

    expect(dropdown.style.maxHeight).toBe('145px');
    expect(dropdown.scrollTop).toBe(60);
  });

  it.each([
    ['below', 20, 100, '10px', '90px'],
    ['above', 85, 100, '-4px', '90px'],
  ])('covers no more of the text than the least height needs, when there is a little too little room %s the caret', (_, caret, height, top, maxHeight) => {
    // As in a browser, unlike the zero height jsdom gives it.
    content.style.height = '160px';
    root.style.height = `${height}px`;
    caretAt(caret);
    editor.placeDropdown(dropdown, 3, 7);

    expect(dropdown.style.top).toBe(top);
    expect(dropdown.style.maxHeight).toBe(maxHeight);
  });

  it('keeps the place of a dropdown in a minimized composer, whose editor is collapsed', async () => {
    caretAt(20);
    editor.placeDropdown(dropdown, 3, 7);
    root.style.visibility = 'hidden';
    root.style.height = '10px';
    await resizeViewport();
    expect(dropdown.style.top).toBe('35px');

    root.style.visibility = '';
    root.style.height = '180px';
    await resizeViewport();
    expect(dropdown.style.maxHeight).toBe('145px');
  });

  it('leaves a dropdown that has been hidden alone', async () => {
    caretAt(20);
    editor.placeDropdown(dropdown, 3, 7);
    dropdown.style.display = 'none';
    await resizeViewport();

    expect(dropdown.style.display).toBe('none');
  });

  it('stops placing dropdowns once the editor is removed', async () => {
    const caret = caretAt(20);
    editor.placeDropdown(dropdown, 3, 7);
    caret.mockClear();
    // Jest's setup runs animation frames at once, but the editor can be removed before one runs.
    jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => setTimeout(callback, 0) as unknown as number);
    viewport.dispatchEvent(new Event('resize'));
    m.mount(root, null);
    await resizeViewport();

    expect(caret).not.toHaveBeenCalled();
  });
});
