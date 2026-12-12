import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import { app } from '../../../../src/forum';
import ComposerState from '../../../../src/forum/states/ComposerState';
import Component from '../../../../src/common/Component';

beforeAll(() => bootstrapForum());

afterEach(() => jest.restoreAllMocks());

describe('ComposerState exit confirmation defaults', () => {
  let composer: ComposerState;
  let changed: boolean;

  beforeEach(() => {
    composer = new ComposerState();
    composer.position = ComposerState.Position.NORMAL;
    changed = true;
    composer.preventClosingWhen(() => changed, 'Discard your reply?');
  });

  it('has unsaved changes when the preventClosingWhen callback says so', () => {
    expect(composer.hasUnsavedChanges()).toBe(true);

    changed = false;
    expect(composer.hasUnsavedChanges()).toBe(false);
  });

  it('has no unsaved changes without a preventClosingWhen callback', () => {
    composer.clear();

    expect(composer.hasUnsavedChanges()).toBe(false);
    expect(composer.exitConfirmationMessage()).toBeUndefined();
  });

  it('needs confirmation only while visible with unsaved changes', () => {
    expect(composer.needsExitConfirmation()).toBe(true);

    changed = false;
    expect(composer.needsExitConfirmation()).toBe(false);

    changed = true;
    composer.position = ComposerState.Position.HIDDEN;
    expect(composer.needsExitConfirmation()).toBe(false);
  });

  it('asks with the preventClosingWhen message', () => {
    expect(composer.exitConfirmationMessage()).toBe('Discard your reply?');
  });

  it('is confirming exit only while the dialog is open', async () => {
    let answer!: (confirmed: boolean) => void;
    jest.spyOn(app, 'confirm').mockReturnValue(new Promise((resolve) => (answer = resolve)));

    expect(composer.isConfirmingExit()).toBe(false);

    const confirming = composer.confirmExit();
    expect(composer.isConfirmingExit()).toBe(true);

    answer(false);
    await confirming;
    expect(composer.isConfirmingExit()).toBe(false);
  });
});

describe('ComposerState exit confirmation overrides', () => {
  class OtherBody extends Component {}

  it('asks with an overridden message', async () => {
    class MessageComposer extends ComposerState {
      exitConfirmationMessage() {
        return 'Your draft is saved. Close anyway?';
      }
    }
    const composer = new MessageComposer();
    composer.position = ComposerState.Position.NORMAL;
    composer.preventClosingWhen(() => true, 'Discard your reply?');
    const confirm = jest.spyOn(app, 'confirm').mockResolvedValue(false);

    await composer.close();

    expect(confirm).toHaveBeenCalledWith(expect.objectContaining({ message: 'Your draft is saved. Close anyway?' }));
  });

  it('closes and loads without asking when hasUnsavedChanges says nothing would be lost', async () => {
    class SavedComposer extends ComposerState {
      hasUnsavedChanges() {
        return false;
      }
    }
    const composer = new SavedComposer();
    composer.position = ComposerState.Position.NORMAL;
    composer.preventClosingWhen(() => true, 'Discard your reply?');
    const confirm = jest.spyOn(app, 'confirm');

    expect(composer.needsExitConfirmation()).toBe(false);

    composer.load(OtherBody as any, {});
    expect(composer.bodyMatches(OtherBody)).toBe(true);

    composer.position = ComposerState.Position.NORMAL;
    composer.preventClosingWhen(() => true, 'Discard your reply?');
    composer.close();
    expect(composer.isVisible()).toBe(false);
    expect(confirm).not.toHaveBeenCalled();
  });

  describe('when needsExitConfirmation always asks', () => {
    class AskingComposer extends ComposerState {
      needsExitConfirmation() {
        return this.isVisible();
      }
    }

    let composer: AskingComposer;

    beforeEach(() => {
      composer = new AskingComposer();
      composer.position = ComposerState.Position.NORMAL;
    });

    it('asks before closing, even without a preventClosingWhen callback', async () => {
      const confirm = jest.spyOn(app, 'confirm').mockResolvedValue(false);

      await composer.close();

      expect(confirm).toHaveBeenCalledTimes(1);
      expect(composer.isVisible()).toBe(true);
    });

    it('asks before loading another body', async () => {
      const confirm = jest.spyOn(app, 'confirm').mockResolvedValue(false);
      const body = composer.body;

      await composer.load(OtherBody as any, {});

      expect(confirm).toHaveBeenCalledTimes(1);
      expect(composer.body).toBe(body);
    });

    it('loads the other body once the user agrees', async () => {
      jest.spyOn(app, 'confirm').mockResolvedValue(true);

      await composer.load(OtherBody as any, {});

      expect(composer.bodyMatches(OtherBody)).toBe(true);
    });
  });
});
