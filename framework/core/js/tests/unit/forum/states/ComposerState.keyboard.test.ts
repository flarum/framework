import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/forum';
import ComposerState from '../../../../src/forum/states/ComposerState';
import Component from '../../../../src/common/Component';

beforeAll(() => bootstrapForum());

describe('ComposerState soft keyboard', () => {
  class Body extends Component {}
  const loadBody = () => Promise.resolve({ default: Body }) as any;

  let composer: ComposerState;

  const onIos = (ios: boolean) => {
    (window as any).CSS = { supports: (property: string) => ios && property === '-webkit-touch-callout' };
  };
  const holder = () => document.querySelector('.Composer-keyboardHolder');

  beforeEach(() => {
    onIos(true);
    composer = new ComposerState();
    composer.mounted = true;
  });

  afterEach(() => {
    composer.releaseKeyboard();
    document.body.innerHTML = '';
    delete (window as any).CSS;
    jest.restoreAllMocks();
  });

  it('focuses a field during the tap, before the body has loaded', () => {
    composer.load(loadBody, {});

    expect(holder()).not.toBeNull();
    expect(document.activeElement).toBe(holder());
  });

  it('focuses a field during the tap that restores a minimized composer', () => {
    composer.position = ComposerState.Position.MINIMIZED;

    composer.show();

    expect(document.activeElement).toBe(holder());
  });

  it('leaves focus alone when the composer is already open', () => {
    composer.position = ComposerState.Position.NORMAL;

    composer.show();

    expect(holder()).toBeNull();
  });

  it('removes the field once focus moves on', async () => {
    const editor = document.body.appendChild(document.createElement('textarea'));
    await composer.load(loadBody, {});

    editor.focus();

    expect(holder()).toBeNull();
    expect(document.activeElement).toBe(editor);
  });

  it('uses one field for loading and showing', async () => {
    await composer.load(loadBody, {});
    composer.show();

    expect(document.querySelectorAll('.Composer-keyboardHolder')).toHaveLength(1);
  });

  it('removes the field when the body fails to load', async () => {
    await expect(composer.load(() => Promise.reject(new Error('offline')) as any, {})).rejects.toThrow('offline');

    expect(holder()).toBeNull();
  });

  it('removes the field when the composer itself fails to load', async () => {
    composer.mounted = false;
    jest.spyOn(m, 'mount').mockImplementation(() => {
      throw new Error('offline');
    });
    await composer.load(loadBody, {});
    expect(holder()).not.toBeNull();

    await expect(composer.show()).rejects.toThrow('offline');

    expect(holder()).toBeNull();
  });

  describe('typing before the composer is ready', () => {
    const execCommand = jest.fn();
    const type = (text: string) => (composer as any).keyboardHolder && ((holder() as HTMLInputElement).value = text);

    beforeEach(() => {
      jest.useFakeTimers();
      execCommand.mockClear();
      (document as any).execCommand = execCommand;
      composer.holdKeyboard();
    });

    afterEach(() => {
      jest.useRealTimers();
      delete (document as any).execCommand;
    });

    it('goes into the field of the composer that takes over the focus', () => {
      document.body.insertAdjacentHTML('beforeend', '<div class="Composer"><textarea></textarea></div>');
      type('Hel');

      document.querySelector('textarea')!.focus();
      jest.runAllTimers();

      expect(execCommand).toHaveBeenCalledWith('insertText', false, 'Hel');
    });

    it('stays out of fields elsewhere on the page', () => {
      document.body.insertAdjacentHTML('beforeend', '<textarea></textarea>');
      type('Hel');

      document.querySelector('textarea')!.focus();
      jest.runAllTimers();

      expect(execCommand).not.toHaveBeenCalled();
    });
  });

  it('removes the field when the composer is hidden', async () => {
    await composer.load(loadBody, {});
    composer.hide();

    expect(holder()).toBeNull();
  });

  it('does not take focus from content the user is asked about', () => {
    jest.spyOn(app, 'confirm').mockReturnValue(new Promise(() => {}));
    composer.position = ComposerState.Position.NORMAL;
    composer.preventClosingWhen(() => true, 'Discard your reply?');

    composer.load(loadBody, {});

    expect(holder()).toBeNull();
  });

  it('does nothing in browsers that open the keyboard whenever a field is focused', () => {
    onIos(false);

    composer.load(loadBody, {});

    expect(holder()).toBeNull();
  });
});
