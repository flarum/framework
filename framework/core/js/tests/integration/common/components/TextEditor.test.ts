import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/forum';
import TextEditor from '../../../../src/common/components/TextEditor';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => {
  jest.restoreAllMocks();
  document.body.innerHTML = '';
});

const flushPromises = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * Mounts an editor whose loading finishes only when the test says so, the
 * way an extension's loader (an editor driver, say) holds it up.
 */
function mountEditor(attrs: Record<string, unknown> = {}) {
  let finishLoading!: () => void;
  const loading = new Promise<void>((resolve) => (finishLoading = resolve));

  const oninit = TextEditor.prototype.oninit;
  jest.spyOn(TextEditor.prototype, 'oninit').mockImplementation(function (this: any, vnode: any) {
    oninit.call(this, vnode);
    this._loaders.push(() => loading);
  });

  const root = document.createElement('div');
  document.body.appendChild(root);

  const composer: any = { editor: null, releaseKeyboard: jest.fn() };
  const onTextEditorBuilt = jest.fn();

  m.mount(root, { view: () => m(TextEditor as any, { composer, onTextEditorBuilt, value: '', ...attrs }) });

  return { root, composer, onTextEditorBuilt, finishLoading, remove: () => m.mount(root, null) };
}

describe('TextEditor', () => {
  // The composer can be closed, or the page left, while the editor is still
  // loading. The editor then has nothing on the page to build into.
  it('builds nothing once it has been removed while loading', async () => {
    const buildEditor = jest.spyOn(TextEditor.prototype, 'buildEditor').mockImplementation(() => ({} as any));
    const editor = mountEditor();

    editor.remove();
    editor.finishLoading();
    await flushPromises();

    expect(buildEditor).not.toHaveBeenCalled();
    expect(editor.composer.editor).toBeNull();
    expect(editor.onTextEditorBuilt).not.toHaveBeenCalled();
  });

  // Inserting a mention or a quote focuses the editor before the composer does.
  it.each([true, false])(
    'leaves scrolling to the focused editor to the browser, unless the composer focuses in place (in place: %s)',
    async (inPlace) => {
      const editor = mountEditor({ onchange: jest.fn() });
      editor.finishLoading();
      await flushPromises();
      editor.composer.focusesInPlace = () => inPlace;
      const focus = jest.spyOn(editor.root.querySelector('textarea')!, 'focus');

      editor.composer.editor.insertAtCursor('@alice ');

      expect(focus.mock.calls[0]).toEqual(inPlace ? [{ preventScroll: true }] : []);
      editor.remove();
    }
  );

  it('builds into its container once loaded', async () => {
    const driver = {};
    const buildEditor = jest.spyOn(TextEditor.prototype, 'buildEditor').mockImplementation(() => driver as any);
    const editor = mountEditor();

    editor.finishLoading();
    await flushPromises();

    expect(buildEditor).toHaveBeenCalledWith(editor.root.querySelector('.TextEditor-editorContainer'));
    expect(editor.composer.editor).toBe(driver);
    expect(editor.onTextEditorBuilt).toHaveBeenCalledTimes(1);

    editor.remove();
  });

  it('lets go of the soft keyboard when it fails to load', () => {
    let fail!: (error: Error) => void;
    const loading = { then: (_built: unknown, failed: typeof fail) => (fail = failed) };
    jest.spyOn(TextEditor.prototype, '_load').mockReturnValue(loading as any);
    const editor = mountEditor();

    // Still thrown, so that the browser reports it.
    expect(() => fail(new Error('offline'))).toThrow('offline');

    expect(editor.composer.releaseKeyboard).toHaveBeenCalledTimes(1);
    expect(editor.onTextEditorBuilt).not.toHaveBeenCalled();

    editor.remove();
  });

  // On phones the submit button's visible label is hidden, leaving only its icon.
  it('names the submit button after its label', async () => {
    const editor = mountEditor({ submitLabel: 'Post Reply' });

    editor.finishLoading();
    await flushPromises();

    expect(editor.root.querySelector('.item-submit button')?.getAttribute('aria-label')).toBe('Post Reply');

    editor.remove();
  });
});
