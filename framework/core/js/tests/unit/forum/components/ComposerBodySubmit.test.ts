import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import m from 'mithril';
import type Mithril from 'mithril';
import { app } from '../../../../src/forum';
import ComposerBody, { type IComposerBodyAttrs } from '../../../../src/forum/components/ComposerBody';
import ComposerState from '../../../../src/forum/states/ComposerState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

const flushPromises = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('ComposerBody submitting', () => {
  let root: HTMLElement;
  let save: jest.Mock;
  let body: Body;

  class Body extends ComposerBody {
    oninit(vnode: Mithril.Vnode<IComposerBodyAttrs, this>) {
      super.oninit(vnode);
      body = this;
    }

    onsubmit() {
      this.loading = true;
      save();
    }
  }

  const button = () => root.querySelector<HTMLButtonElement>('.item-submit button')!;

  beforeEach(async () => {
    save = jest.fn();
    root = document.createElement('div');
    document.body.appendChild(root);

    const composer = new ComposerState();
    const attrs: IComposerBodyAttrs = { composer, submitLabel: 'Post Reply', placeholder: '', user: null, confirmExit: '', disabled: false };
    m.mount(root, { view: () => m(Body, { ...attrs }) });
    await flushPromises();
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  // On phones the button sits in the header, above the overlay that covers the composer while it saves.
  it('saves once when the button is tapped again before the redraw', () => {
    button().click();
    button().click();

    expect(save).toHaveBeenCalledTimes(1);
  });

  it('disables the button while saving', () => {
    expect(button().disabled).toBe(false);

    button().click();
    m.redraw.sync();

    expect(button().disabled).toBe(true);
  });

  it('can be submitted again after saving failed', () => {
    button().click();
    m.redraw.sync();
    expect(button().disabled).toBe(true);

    body.loaded();
    m.redraw.sync();

    expect(button().disabled).toBe(false);
    button().click();

    expect(save).toHaveBeenCalledTimes(2);
  });
});
