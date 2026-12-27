import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import Button from '../../../../src/common/components/Button';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';
import { app } from '../../../../src/forum';

beforeAll(() => bootstrapForum());

describe('Button displays as expected', () => {
  beforeAll(() => {
    app.boot();
  });

  it('renders button with text and icon', () => {
    const button = mq(
      m(
        Button,
        {
          icon: 'fas fa-check',
          'aria-label': 'Aria label',
        },
        'Submit'
      )
    );

    expect(button).toHaveElement('button.hasIcon');
    expect(button).toHaveElementAttr('button', 'aria-label', 'Aria label');
    expect(button).toHaveElement('.Button-label');
    expect(button).toContainRaw('Submit');
    expect(button).toHaveElement('.icon.fas.fa-check');
  });

  it('can be disabled', () => {
    const onclick = jest.fn();
    const button = mq(
      Button,
      {
        disabled: true,
        onclick,
      },
      'Submit'
    );

    expect(button).toHaveElement('button.disabled');
    button.click('button');
    expect(onclick).not.toHaveBeenCalled();
  });

  it('can be clicked', () => {
    const onclick = jest.fn();
    const button = mq(Button, { onclick });
    button.click('button');
    expect(onclick).toHaveBeenCalled();
  });

  it('can be loading', () => {
    const onclick = jest.fn();
    const button = mq(
      Button,
      {
        loading: true,
        onclick,
      },
      'Submit'
    );

    expect(button).toHaveElement('.loading');
    button.click('button');
    expect(onclick).not.toHaveBeenCalled();
  });
});

describe('Button in a form', () => {
  let root: HTMLElement;
  let onsubmit: jest.Mock<(e: Event) => void>;

  beforeEach(() => {
    root = document.body.appendChild(document.createElement('div'));
    onsubmit = jest.fn((e: Event) => e.preventDefault());
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  function click(attrs: Record<string, unknown>) {
    m.mount(root, { view: () => m('form', { onsubmit }, m(Button, { type: 'submit', ...attrs }, 'Save')) });
    root.querySelector('button')!.click();
  }

  it('submits the form', () => {
    click({});

    expect(onsubmit).toHaveBeenCalledTimes(1);
  });

  it('does not reset the form while loading', () => {
    const onreset = jest.fn();
    m.mount(root, { view: () => m('form', { onreset }, m(Button, { type: 'reset', loading: true }, 'Reset')) });
    root.querySelector('button')!.click();

    expect(onreset).not.toHaveBeenCalled();
  });

  it('does not submit the form while loading, but can still take focus', () => {
    const onclick = jest.fn();
    click({ loading: true, onclick });

    expect(onsubmit).not.toHaveBeenCalled();
    expect(onclick).not.toHaveBeenCalled();

    root.querySelector('button')!.focus();
    expect(document.activeElement).toBe(root.querySelector('button'));
  });
});

describe('Button forwards noStyleOverride to its icon', () => {
  beforeAll(() => app.boot());

  afterEach(() => app.forum.pushAttributes({ fontAwesomeForcedStyle: null }));

  it('rewrites the icon style by default when the forum forces one', () => {
    app.forum.pushAttributes({ fontAwesomeForcedStyle: 'fa-duotone fa-light' });

    const button = mq(Button, { icon: 'fa-regular fa-sun' }, 'x');

    expect(button.rootEl.querySelector('.Button-icon')?.className).not.toContain('fa-regular');
  });

  it('keeps the declared icon style when noStyleOverride is set', () => {
    app.forum.pushAttributes({ fontAwesomeForcedStyle: 'fa-duotone fa-light' });

    const button = mq(Button, { icon: 'fa-regular fa-sun', noStyleOverride: true }, 'x');

    expect(button.rootEl.querySelector('.Button-icon')?.className).toContain('fa-regular');
  });
});

describe('Button accessibility warning', () => {
  const forumResource = () => app.data.resources.find((resource) => resource.type === 'forums')!;
  let warn: jest.SpiedFunction<typeof console.warn>;

  beforeAll(() => app.boot());

  beforeEach(() => {
    forumResource().attributes!.debug = true;
    warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
  });

  afterEach(() => {
    warn.mockRestore();
    delete forumResource().attributes!.debug;
  });

  it('warns about an icon-only button without an accessible name', () => {
    mq(Button, { icon: 'fas fa-check' });

    expect(warn).toHaveBeenCalledTimes(1);
  });

  it('accepts a name given by aria-labelledby', () => {
    mq(Button, { icon: 'fas fa-check', 'aria-labelledby': 'some-heading' });

    expect(warn).not.toHaveBeenCalled();
  });
});
