import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import FormModal from '../../../../src/common/components/FormModal';
import RequestError from '../../../../src/common/utils/RequestError';
import ModalManagerState from '../../../../src/common/states/ModalManagerState';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';

beforeAll(() => bootstrapForum());

describe('FormModal displays as expected', () => {
  it('renders', () => {
    const modal = mq(
      m(TestFormModal, {
        state: new ModalManagerState(),
        animateShow: () => {},
        animateHide: () => {},
      })
    );

    expect(modal).toHaveElement('form');
    expect(modal).toContainRaw('test title');
    expect(modal).toContainRaw('test content');
    expect(modal).toHaveElement('.TestClass');
  });

  it('submits', () => {
    const onsubmit = jest.fn();
    const modal = mq(TestFormModal, {
      state: new ModalManagerState(),
      animateShow: () => {},
      animateHide: () => {},
      onsubmit,
    });

    // @ts-ignore
    modal.trigger('form', 'submit', {});

    expect(onsubmit).toHaveBeenCalled();
  });
});

describe('FormModal onerror', () => {
  function requestError(errors: unknown): RequestError {
    const error = new RequestError(422, JSON.stringify({ errors }), { url: '/api/test' } as any, {} as any);

    error.alert = { type: 'error', content: 'Validation failed' };

    return error;
  }

  function modalWithFields(names: string[]) {
    const modal = Object.create(TestFormModal.prototype) as TestFormModal;
    const selected: string[] = [];
    const element = document.createElement('div');
    const form = document.createElement('form');

    for (const name of names) {
      const input = document.createElement('input');
      input.name = name;
      input.value = 'hello';
      jest.spyOn(input, 'select').mockImplementation(() => void selected.push(name));
      form.appendChild(input);
    }

    element.appendChild(form);
    modal.element = element;

    return { modal, selected };
  }

  it('selects the matching field for a relationships pointer without throwing', () => {
    const { modal, selected } = modalWithFields(['title', 'user']);
    const error = requestError([{ detail: 'required', source: { pointer: '/data/relationships/user' } }]);

    expect(() => modal.onerror(error)).not.toThrow();
    expect(modal.alertAttrs).toEqual(error.alert);
    expect(selected).toEqual(['user']);
  });

  it('selects the matching field for an attributes pointer', () => {
    const { modal, selected } = modalWithFields(['title', 'user']);
    const error = requestError([{ detail: 'required', source: { pointer: '/data/attributes/title' } }]);

    expect(() => modal.onerror(error)).not.toThrow();
    expect(selected).toEqual(['title']);
  });

  it('selects a field whose name is not a valid unquoted identifier', () => {
    const { modal, selected } = modalWithFields(['title', 'items.0']);

    expect(() => modal.onerror(requestError([{ source: { pointer: '/data/attributes/items.0' } }]))).not.toThrow();
    expect(selected).toEqual(['items.0']);
  });

  it('selects a field whose name contains quotes and brackets', () => {
    const name = 'a"b]';
    const { modal, selected } = modalWithFields([name]);

    expect(() => modal.onerror(requestError([{ source: { pointer: `/data/attributes/${name}` } }]))).not.toThrow();
    expect(selected).toEqual([name]);
  });

  it('does not throw when the first error has no source pointer', () => {
    const { modal, selected } = modalWithFields(['title']);

    expect(() => modal.onerror(requestError([{ detail: 'something went wrong' }]))).not.toThrow();
    expect(modal.alertAttrs).toEqual({ type: 'error', content: 'Validation failed' });
    expect(selected).toEqual([]);
  });

  it('does not throw when the pointer maps to no form field', () => {
    const { modal, selected } = modalWithFields(['title']);

    expect(() => modal.onerror(requestError([{ source: { pointer: '/data/relationships/missing' } }]))).not.toThrow();
    expect(selected).toEqual([]);
  });

  it('falls through unmatched pointers and stops at the first matching field', () => {
    const { modal, selected } = modalWithFields(['title', 'user']);
    const error = requestError([
      { detail: 'first' },
      { source: { pointer: '/data/relationships/missing' } },
      { source: { pointer: '/data/attributes/title' } },
      { source: { pointer: '/data/relationships/user' } },
    ]);

    expect(() => modal.onerror(error)).not.toThrow();
    expect(selected).toEqual(['title']);
  });

  it('skips a pointer that identifies the attributes container', () => {
    const { modal, selected } = modalWithFields(['attributes', 'title']);
    const error = requestError([{ source: { pointer: '/data/attributes' } }, { source: { pointer: '/data/attributes/title' } }]);

    expect(() => modal.onerror(error)).not.toThrow();
    expect(selected).toEqual(['title']);
  });

  it('does not select an unrelated field for a nested relationship pointer', () => {
    const { modal, selected } = modalWithFields(['id', 'title']);
    const error = requestError([{ source: { pointer: '/data/relationships/user/data/id' } }, { source: { pointer: '/data/attributes/title' } }]);

    expect(() => modal.onerror(error)).not.toThrow();
    expect(selected).toEqual(['title']);
  });

  it('resolves a nested relationship pointer to the relationship field, not the nested segment', () => {
    const { modal, selected } = modalWithFields(['id', 'user', 'title']);
    const error = requestError([{ source: { pointer: '/data/relationships/user/data/id' } }, { source: { pointer: '/data/attributes/title' } }]);

    expect(() => modal.onerror(error)).not.toThrow();
    expect(selected).toEqual(['user']);
  });

  it('skips a pointer that identifies the relationships container', () => {
    const { modal, selected } = modalWithFields(['relationships', 'title']);
    const error = requestError([{ source: { pointer: '/data/relationships' } }, { source: { pointer: '/data/attributes/title' } }]);

    expect(() => modal.onerror(error)).not.toThrow();
    expect(selected).toEqual(['title']);
  });

  it('unescapes JSON pointer tokens in field names', () => {
    const { modal, selected } = modalWithFields(['a/b']);

    expect(() => modal.onerror(requestError([{ source: { pointer: '/data/attributes/a~1b' } }]))).not.toThrow();
    expect(selected).toEqual(['a/b']);
  });
});

describe('FormModal focus after an error', () => {
  let root: HTMLElement;

  beforeEach(() => {
    root = document.createElement('div');
    document.body.appendChild(root);
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  // In the document, because detached elements can't take focus.
  function loadingModal(component: typeof TestFormModal): TestFormModal {
    let modal!: TestFormModal;

    m.mount(root, {
      view: () =>
        m(component as any, {
          state: new ModalManagerState(),
          animateShow: () => {},
          animateHide: () => {},
          oncreate: (vnode: any) => (modal = vnode.state),
        }),
    });

    (modal as any).loading = true;
    m.redraw.sync();

    expect(root.querySelectorAll('input:disabled')).toHaveLength(root.querySelectorAll('input').length);

    return modal;
  }

  function errorWithStatus(status: number, errors: unknown[] = []): RequestError {
    const error = new RequestError(status, JSON.stringify({ errors }), { url: '/api/test' } as any, {} as any);

    error.alert = { type: 'error', content: 'Failed' };

    return error;
  }

  it('focuses the invalid field, which was disabled while loading', () => {
    const modal = loadingModal(DisabledWhileLoadingModal);

    modal.onerror(errorWithStatus(422, [{ source: { pointer: '/data/attributes/email' } }]));

    expect((document.activeElement as HTMLInputElement).name).toBe('email');
  });

  it('focuses the first field when the error is not about a field', () => {
    const modal = loadingModal(DisabledWhileLoadingModal);

    modal.onerror(errorWithStatus(500));

    expect((document.activeElement as HTMLInputElement).name).toBe('username');
  });

  it('passes over a field that stays disabled', () => {
    const modal = loadingModal(DisabledWhileLoadingModal);

    modal.onerror(errorWithStatus(422, [{ source: { pointer: '/data/attributes/provided' } }, { source: { pointer: '/data/attributes/email' } }]));

    expect((document.activeElement as HTMLInputElement).name).toBe('email');
  });

  it('leaves the loading state to whoever set it', () => {
    const modal = loadingModal(DisabledWhileLoadingModal);

    modal.onerror(errorWithStatus(422, [{ source: { pointer: '/data/attributes/email' } }]));

    expect((modal as any).loading).toBe(true);
  });

  it('redraws again later, for changes made once the request has rejected', async () => {
    const modal = loadingModal(DisabledWhileLoadingModal);

    modal.onerror(errorWithStatus(500));
    (modal as any).loading = false;
    modal.alertAttrs = { type: 'error', content: 'Changed afterwards' };
    await new Promise((resolve) => setTimeout(resolve, 50));

    expect(root.textContent).toContain('Changed afterwards');
  });

  it.each([
    ['the first option of a radio group with none chosen', null, 'spam'],
    ['the chosen option of a radio group', 'other', 'other'],
  ])('focuses %s', (_, chosen, expected) => {
    const modal = loadingModal(DisabledWhileLoadingModal);

    if (chosen) root.querySelector<HTMLInputElement>(`input[value=${chosen}]`)!.checked = true;

    modal.onerror(errorWithStatus(422, [{ source: { pointer: '/data/attributes/reason' } }]));

    expect((document.activeElement as HTMLInputElement).value).toBe(expected);
  });
});

class TestFormModal extends FormModal {
  className(): string {
    return 'TestClass';
  }

  content() {
    return 'test content';
  }

  title() {
    return 'test title';
  }

  onsubmit(e: SubmitEvent) {
    // @ts-ignore
    this.attrs.onsubmit?.(e);
  }
}

class DisabledWhileLoadingModal extends TestFormModal {
  content(): any {
    return [
      m('input', { name: 'username', disabled: this.loading }),
      m('input', { name: 'email', disabled: this.loading }),
      m('input', { name: 'provided', disabled: true }),
      m('input', { type: 'radio', name: 'reason', value: 'spam', disabled: this.loading }),
      m('input', { type: 'radio', name: 'reason', value: 'other', disabled: this.loading }),
    ];
  }
}
