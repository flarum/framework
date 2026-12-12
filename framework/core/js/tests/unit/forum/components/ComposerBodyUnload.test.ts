import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import ComposerBody from '../../../../src/forum/components/ComposerBody';
import ComposerState from '../../../../src/forum/states/ComposerState';

beforeAll(() => bootstrapForum());

describe('ComposerBody leaving the page', () => {
  class Body extends ComposerBody {
    onsubmit() {}
  }

  const unloadCheck = (composer: ComposerState, attrs: Record<string, unknown>) => {
    const body = new Body();
    body.oninit({ attrs: { composer, originalContent: '', ...attrs } } as any);
    composer.fields.content('Some text');

    return () => (body.view() as any).attrs.when();
  };

  it('asks when the composer has unsaved changes', () => {
    const composer = new ComposerState();

    expect(unloadCheck(composer, { confirmExit: 'Discard your reply?' })()).toBe(true);
  });

  it('follows an overridden hasUnsavedChanges()', () => {
    class SavedComposer extends ComposerState {
      hasUnsavedChanges() {
        return false;
      }
    }

    expect(unloadCheck(new SavedComposer(), { confirmExit: 'Discard your reply?' })()).toBe(false);
  });

  it('keeps checking the body changes when an exit question is added after it was created', () => {
    const composer = new ComposerState();
    const body = new Body();
    body.oninit({ attrs: { composer, originalContent: '' } } as any);
    composer.fields.content('Some text');
    (body as any).attrs = { ...(body as any).attrs, confirmExit: 'Discard your reply?' };

    expect((body.view() as any).attrs.when()).toBe(true);
  });

  it('falls back to the body changes when it gives no exit question', () => {
    class SavedComposer extends ComposerState {
      hasUnsavedChanges() {
        return false;
      }
    }

    expect(unloadCheck(new SavedComposer(), {})()).toBe(true);
  });
});
