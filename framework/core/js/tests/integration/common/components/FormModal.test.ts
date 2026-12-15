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
      input.addEventListener('select', () => selected.push(name));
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
