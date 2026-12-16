import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import Dropdown from '../../../../src/common/components/Dropdown';
import SelectDropdown from '../../../../src/common/components/SelectDropdown';
import SplitDropdown from '../../../../src/common/components/SplitDropdown';
import Button from '../../../../src/common/components/Button';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';

beforeAll(() => bootstrapForum());

describe('Dropdown displays as expected', () => {
  it('renders a split dropdown with a tooltip on its primary action', () => {
    const dropdown = mq(m(SplitDropdown, { tooltip: 'Get an email when there are new posts' }, [m(Button, 'Follow'), m(Button, 'Ignore')]));

    // The tooltip describes the action; the button is named after its label.
    expect(dropdown).toHaveElement('button.SplitDropdown-button[aria-label="Follow"]');
    expect(dropdown).toHaveElement('button.Dropdown-toggle');
  });

  it('renders', () => {
    const dropdown = mq(
      m(
        Dropdown,
        {
          label: 'click me!',
          icon: 'fas fa-cog',
          tooltip: 'tooltip!',
          caretIcon: 'fas fa-caret-down',
          buttonClassName: 'buttonClassName',
          accessibleToggleLabel: 'toggle',
          menuClassName: 'menuClassName',
          onshow: jest.fn(),
          onhide: jest.fn(),
        },
        [m(Button, { onclick: jest.fn() }, 'button 1'), m(Button, { onclick: jest.fn() }, 'button 2')]
      )
    );
    expect(dropdown).toContainRaw('click me!');
  });

  it('puts the visible label first in the accessible name', () => {
    const dropdown = mq(m(Dropdown, { label: 'Latest', accessibleToggleLabel: 'Change sorting' }, [m(Button, 'one')]));

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Latest, Change sorting');
  });

  it('uses the accessible label alone when there is no visible label', () => {
    const dropdown = mq(m(Dropdown, { icon: 'fas fa-cog', accessibleToggleLabel: 'Change sorting' }, [m(Button, 'one')]));

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Change sorting');
  });

  it('does not repeat a visible label the accessible label already contains', () => {
    const dropdown = mq(m(Dropdown, { label: 'Sorting', accessibleToggleLabel: 'Change sorting' }, [m(Button, 'one')]));

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Change sorting');
  });

  it('keeps a visible label that the accessible label only contains inside a word', () => {
    const dropdown = mq(m(Dropdown, { label: 'P', accessibleToggleLabel: 'Select text type' }, [m(Button, 'one')]));

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'P, Select text type');
  });

  it('does not repeat a multi-word visible label the accessible label already contains', () => {
    const dropdown = mq(m(Dropdown, { label: 'Text type', accessibleToggleLabel: 'Select text type' }, [m(Button, 'one')]));

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Select text type');
  });

  it.each([
    ['Ж', 'Выберите режим', 'Ж, Выберите режим'],
    ['Café', 'Choose a café', 'Choose a café'],
    ['通知', '查看通知', '查看通知'],
    ['C++', 'Choose a C-style language', 'C++, Choose a C-style language'],
    ['+', 'Insert +', 'Insert +'],
    ['…', 'More actions', '…, More actions'],
  ])('matches the visible label %s against %s as whole words', (label, description, expected) => {
    const dropdown = mq(m(Dropdown, { label, accessibleToggleLabel: description }, [m(Button, 'one')]));

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', expected);
  });

  it.each([
    ['pt_BR', 'P', 'Select text type', 'P, Select text type'],
    ['tr', 'Kategori', 'KATEGORİ seçin', 'KATEGORİ seçin'],
  ])('matches labels in the document language %s', (lang, label, description, expected) => {
    document.documentElement.lang = lang;

    try {
      const dropdown = mq(m(Dropdown, { label, accessibleToggleLabel: description }, [m(Button, 'one')]));

      expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', expected);
    } finally {
      document.documentElement.lang = '';
    }
  });

  it('names a select dropdown after its active option', () => {
    const dropdown = mq(
      m(SelectDropdown, { defaultLabel: 'All Discussions', accessibleToggleLabel: 'Toggle navigation dropdown menu' }, [
        m(Button, { active: false }, 'Following'),
        m(Button, { active: true }, 'Tags'),
      ])
    );

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Tags, Toggle navigation dropdown menu');
  });

  it('names a select dropdown after its default label when no option is active', () => {
    const dropdown = mq(
      m(SelectDropdown, { defaultLabel: 'All Discussions', accessibleToggleLabel: 'Toggle navigation dropdown menu' }, [
        m(Button, { active: false }, 'Following'),
      ])
    );

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'All Discussions, Toggle navigation dropdown menu');
  });

  it('accepts a translated accessible label, which the translator returns as an array', () => {
    app.translator.addTranslations({ 'core.forum.index.toggle_sidenav_dropdown_accessible_label': 'Toggle navigation dropdown menu' });

    const label = app.translator.trans('core.forum.index.toggle_sidenav_dropdown_accessible_label');
    expect(Array.isArray(label)).toBe(true);

    const dropdown = mq(
      m(SelectDropdown, { defaultLabel: 'All Discussions', accessibleToggleLabel: label as any }, [m(Button, { active: true }, 'Tags')])
    );

    expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Tags, Toggle navigation dropdown menu');
  });

  it('ignores absent children in a conditional label', () => {
    for (const absent of [false, null, undefined, true]) {
      const dropdown = mq(m(Dropdown, { label: m('span', ['Tags', absent]), accessibleToggleLabel: 'Choose a category' }, [m(Button, 'one')]));

      expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Tags, Choose a category');
    }
  });

  it('ignores absent children in a select dropdown option with conditional children', () => {
    for (const absent of [false, null, undefined]) {
      const dropdown = mq(
        m(SelectDropdown, { defaultLabel: 'All Discussions', accessibleToggleLabel: 'Choose a category' }, [
          m(Button, { active: true }, ['Tags', absent]),
        ])
      );

      expect(dropdown).toHaveElementAttr('button.Dropdown-toggle', 'aria-label', 'Tags, Choose a category');
    }
  });
});

describe('Dropdown viewport alignment', () => {
  afterEach(() => {
    jest.restoreAllMocks();
  });

  it.each([
    ['rtl', -120, true],
    ['rtl', 150, false],
    ['rtl', 450, false],
    ['ltr', 450, true],
    ['ltr', 20, false],
  ])('handles %s menus at left=%s', (direction, left, alignedToEnd) => {
    const root = document.createElement('div');
    document.body.append(root);

    jest.spyOn($.fn, 'offset').mockReturnValue({ top: 100, left: left as number });
    jest.spyOn($.fn, 'width').mockImplementation(function (this: JQuery) {
      return this[0] === window ? 500 : 200;
    });

    try {
      m.mount(root, { view: () => m(Dropdown, { label: 'Sorting' }, [m(Button, 'Latest')]) });
      const menu = root.querySelector<HTMLElement>('.Dropdown-menu')!;
      menu.style.direction = direction as string;

      $(root.firstElementChild!).trigger('shown.bs.dropdown');

      expect(menu.classList.contains('Dropdown-menu--right')).toBe(alignedToEnd);
    } finally {
      m.mount(root, null);
      root.remove();
    }
  });

  it('opens a menu near the viewport bottom upwards every time', () => {
    const root = document.createElement('div');
    document.body.append(root);

    jest.spyOn($.fn, 'offset').mockImplementation(function (this: JQuery) {
      return { top: this.hasClass('Dropdown-menu--top') ? 400 : 650, left: 20 };
    });
    jest.spyOn($.fn, 'height').mockImplementation(function (this: JQuery) {
      return this[0] === window ? 800 : 200;
    });

    try {
      m.mount(root, { view: () => m(Dropdown, { label: 'Sorting' }, [m(Button, 'Latest')]) });
      const menu = root.querySelector<HTMLElement>('.Dropdown-menu')!;

      $(root.firstElementChild!).trigger('shown.bs.dropdown');
      expect(menu.classList.contains('Dropdown-menu--top')).toBe(true);

      $(root.firstElementChild!).trigger('shown.bs.dropdown');
      expect(menu.classList.contains('Dropdown-menu--top')).toBe(true);
    } finally {
      m.mount(root, null);
      root.remove();
    }
  });

  it('allows a subclass to render a menu without the default class', () => {
    class CustomDropdown extends Dropdown {
      getMenu(items: Parameters<Dropdown['getMenu']>[0]) {
        return m('ul.Custom-menu', items);
      }
    }

    const root = document.createElement('div');
    document.body.append(root);

    try {
      m.mount(root, { view: () => m(CustomDropdown, { label: 'Sorting' }, [m(Button, 'Latest')]) });

      expect(() => $(root.firstElementChild!).trigger('shown.bs.dropdown')).not.toThrow();
    } finally {
      m.mount(root, null);
      root.remove();
    }
  });
});

describe('Dropdown opening and closing', () => {
  let root: HTMLElement;

  beforeEach(() => {
    root = document.createElement('div');
    document.body.append(root);
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  const isOpen = () => root.firstElementChild!.classList.contains('open');

  function mountOpen(onhide: () => void): Element {
    m.mount(root, { view: () => m(Dropdown, { label: 'Sorting', onhide }, [m(Button, 'Latest')]) });
    const toggle = root.querySelector('.Dropdown-toggle')!;

    ($(toggle) as any).dropdown('toggle');
    expect(isOpen()).toBe(true);

    return toggle;
  }

  it('opens when its toggle is clicked', () => {
    const onshow = jest.fn();
    m.mount(root, { view: () => m(Dropdown, { label: 'Sorting', onshow }, [m(Button, 'Latest')]) });

    root.querySelector<HTMLButtonElement>('.Dropdown-toggle')!.click();

    expect(isOpen()).toBe(true);
    expect(onshow).toHaveBeenCalledTimes(1);
  });

  it('closes when toggled again', () => {
    const onhide = jest.fn();
    const toggle = mountOpen(onhide);

    ($(toggle) as any).dropdown('toggle');

    expect(isOpen()).toBe(false);
    expect(onhide).toHaveBeenCalledTimes(1);
  });

  it('closes when the page is clicked', () => {
    const onhide = jest.fn();
    mountOpen(onhide);

    document.body.click();

    expect(isOpen()).toBe(false);
    expect(onhide).toHaveBeenCalledTimes(1);
  });
});
