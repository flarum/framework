import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import Composer from '../../../../src/forum/components/Composer';
import ReplyComposer from '../../../../src/forum/components/ReplyComposer';
import EditPostComposer from '../../../../src/forum/components/EditPostComposer';

beforeAll(() => bootstrapForum());

describe('Composer focus', () => {
  // jsdom lays nothing out, so jQuery's :visible would match nothing. Give the
  // elements a width so they count as visible, as they would in a browser.
  const visible = <T extends HTMLElement>(el: T): T => {
    Object.defineProperty(el, 'offsetWidth', { configurable: true, get: () => 100 });
    return el;
  };

  // A composer whose header holds a button added by an extension, rendered
  // before the text editor, as in the real composer.
  const mount = (componentClass: unknown, editorInView = false) => {
    const root = document.createElement('div');
    root.className = 'Composer';
    root.innerHTML = `
      <div class="Composer-content">
        <ul class="ComposerBody-header"><li><button type="button" class="Button">Add poll</button></li></ul>
        <div class="TextEditor"><textarea class="FormControl Composer-flexible TextEditor-editor"></textarea></div>
      </div>
    `;
    document.body.appendChild(root);
    root.querySelectorAll<HTMLElement>('button, textarea').forEach(visible);

    const composer = Object.create(Composer.prototype);
    composer.element = root;
    composer.state = { body: { componentClass }, editorInView: () => editorInView };
    composer.attrs = { state: composer.state };

    return { root, composer };
  };

  afterEach(() => {
    document.body.innerHTML = '';
  });

  test.each([
    ['ReplyComposer', ReplyComposer],
    ['EditPostComposer', EditPostComposer],
  ])('%s focuses the text editor, not a button in its header', (_name, componentClass) => {
    const { root, composer } = mount(componentClass);

    composer.focus();

    expect(document.activeElement).toBe(root.querySelector('.TextEditor-editor'));
  });

  // On iOS, that scroll moves a composer opened at the end of the page partly off the screen.
  test.each([
    ['leaves the page where it is when the editor is in view', true],
    ['lets the browser scroll to an editor that may not be', false],
  ])('%s', (_name, editorInView) => {
    const { root, composer } = mount(ReplyComposer, editorInView);
    const focus = jest.spyOn(root.querySelector<HTMLElement>('.TextEditor-editor')!, 'focus');

    composer.focus();

    expect(focus).toHaveBeenCalledTimes(1);
    expect(focus.mock.calls[0]).toEqual(editorInView ? [{ preventScroll: true }] : []);
  });

  test('copes with a composer that has nothing to focus', () => {
    const { root, composer } = mount(ReplyComposer);
    root.querySelector('.TextEditor-editor')!.remove();

    expect(() => composer.focus()).not.toThrow();
  });

  test.each([true, false])('lets go of the soft keyboard once it has slid in (focus: %s)', async (focus) => {
    const { composer } = mount(ReplyComposer);
    const releaseKeyboard = jest.fn();
    composer.state = { releaseKeyboard };
    composer.animateHeightChange = () => Promise.resolve();
    composer.updateTop = () => {};
    composer.focus = jest.fn(() => expect(releaseKeyboard).not.toHaveBeenCalled());

    composer.show(focus);
    await Promise.resolve();

    expect(composer.focus).toHaveBeenCalledTimes(focus ? 1 : 0);
    expect(releaseKeyboard).toHaveBeenCalledTimes(1);
  });
});
