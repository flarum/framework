import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/admin';
import AutocompleteDropdown from '../../../../src/common/components/AutocompleteDropdown';
import ColorPreviewInput from '../../../../src/common/components/ColorPreviewInput';
import ResourceFilterBar from '../../../../src/admin/components/resource/ResourceFilterBar';
import ResourceTable from '../../../../src/admin/components/resource/ResourceTable';
import Model from '../../../../src/common/Model';
import EmailGambit from '../../../../src/common/query/users/EmailGambit';
import { BooleanGambit } from '../../../../src/common/query/IGambit';
import ViewPreferences from '../../../../src/common/resource/ViewPreferences';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import ItemList from '../../../../src/common/utils/ItemList';
import RelationInput from '../../../../src/common/resource/inputs/RelationInput';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import { patchFilter } from '../../../../src/common/resource/fieldsFromDescriptor';
import type { Filter } from '../../../../src/common/resource/types';
import type Mithril from 'mithril';
import { bootAdmin, descriptor, fd, flush, nextFrame, render, requestError, schemaDocument } from '../../../unit/common/resource/fixtures';

class Gadget extends Model {}
class Owner extends Model {}

class ActiveGambit extends BooleanGambit {
  key() {
    return 'active';
  }

  canonicalPattern() {
    return 'is:(active)';
  }

  filterKey() {
    return 'active';
  }
}

const gadgets = descriptor([fd('name', 'string', { sortable: true })], {
  sorts: ['name'],
  filters: [
    { key: 'status', kind: 'enum', enum: ['draft', 'live'] },
    { key: 'active', kind: 'boolean' },
    { key: 'owner', kind: 'relationship', related: 'owners' },
    { key: 'email', kind: 'string' },
    { key: 'color', kind: 'string' },
    { key: 'size', kind: 'enum', enum: ['s', 'm'], enumLabels: { s: 'Small' }, multiple: true },
    { key: 'joined', kind: 'date', range: true },
  ],
});

const text = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`core.${key}`, params, true);
const item = (key: string, selector: string) => `.ResourceTable-filterGroupItem--${key} ${selector}`;

function setUrl(query: string = '') {
  window.history.replaceState(null, '', `/admin#/gadgets?${query}`);
}

function owner(id: string) {
  return app.store.pushObject({ type: 'owners', id, attributes: { name: `Owner ${id}` } } as any)!;
}

function results(models: Model[], links: Record<string, unknown> = {}) {
  return Object.assign([...models], { payload: { data: [], meta: {}, links } });
}

function definitionWith(patches: Record<string, Partial<Filter>>): ResourceDefinition<Gadget> {
  const definition = new ResourceDefinition<Gadget>('gadgets');

  definition.filters = () => {
    const filters = ResourceDefinition.prototype.filters.call(definition);
    Object.entries(patches).forEach(([key, patch]) => patchFilter(filters, key, patch));

    return filters;
  };

  return definition;
}

describe('ResourceTable toolbar', () => {
  let find: jest.Mock<any>;

  beforeAll(() => {
    bootAdmin();
    app.store.models.gadgets = Gadget;
    app.store.models.owners = Owner;
  });

  beforeEach(async () => {
    clearDescriptorCache();
    setUrl();
    app.request = jest.fn(() => Promise.resolve(schemaDocument(gadgets, 'gadgets'))) as any;
    await new ResourceDefinition('gadgets').load();

    find = jest.fn((type: string) => Promise.resolve(results(type === 'owners' ? [owner('7'), owner('8')] : [])));
    jest.spyOn(app.store, 'find').mockImplementation(find as any);
    ViewPreferences.clear();
    window.localStorage.clear();
    (app.search.gambits.gambits as any).gadgets = [EmailGambit, ActiveGambit];
    // mithril-query's DOM (domino) has no layout.
    jest.spyOn(AutocompleteDropdown.prototype as any, 'updateMaxHeight').mockImplementation(() => {});
  });

  afterEach(() => {
    jest.useRealTimers();
    delete (app.search.gambits.gambits as any).gadgets;
    jest.restoreAllMocks();
  });

  const requests = (type: string) => find.mock.calls.filter(([requested]) => requested === type).map(([, params]) => params as any);
  const lastFilter = () => requests('gadgets').at(-1).filter;

  async function rendered(definition = new ResourceDefinition<Gadget>('gadgets')) {
    const { out, modal: table } = await render<ResourceTable<Gadget>>(ResourceTable, { definition });

    return { out, table };
  }

  async function click(out: any, selector: string) {
    out.click(selector);
    await flush();
    await flush();
    out.redraw();
  }

  test('a picked filter is sent, checked in the panel and counted on the button', async () => {
    const { out } = await rendered();

    await click(out, item('status', 'button[data-value=live]'));

    expect(lastFilter()).toEqual({ status: 'live' });
    expect(out).toHaveElement(item('status', 'button[data-value=live][aria-pressed=true]'));
    expect(out).toHaveElementAttr('.ResourceTable-filterButtonLabel', 'data-count', '1');
    expect(out).toHaveElementAttr(
      '.ResourceTable-filterPanel .Dropdown-toggle',
      'aria-label',
      text('admin.resource.table.filter_toggle_label', { count: 1 })
    );
  });

  test('a filter that a gambit covers is left to the search, unless its hideWhenSearchable is false', async () => {
    const { out } = await rendered(definitionWith({ active: { hideWhenSearchable: false } }));

    expect(out).toHaveElement('.AutocompleteDropdown input.ResourceTable-search');
    expect(out).not.toHaveElement('.ResourceTable-filterGroup--email');
    expect(out).toHaveElement('.ResourceTable-filterGroup--active');
    expect(out).toHaveElement('.ResourceTable-filterGroup--color');
  });

  test('each value of a set filter has a chip that names it', async () => {
    owner('8');
    setUrl('filter[-active]=1&filter[owner]=8&filter[size]=s,m&filter[joined]=2024-01-01..');

    const { out } = await rendered();
    const range = text('lib.resource.filter.range_value', { from: '2024-01-01', to: text('lib.resource.filter.range_open') });

    expect(out.find('.ResourceTable-chipText').map((chip: Element) => chip.textContent)).toEqual(
      [
        ['Active', text('lib.resource.filter.no')],
        ['Owner', 'Owner 8'],
        ['Size', 'Small'],
        ['Size', 'm'],
        ['Joined', range],
      ].map(([label, value]) => text('admin.resource.table.filter_label', { label, value }))
    );
  });

  test('a chip removes its value, "Clear filters" all of them; the search stays', async () => {
    setUrl('filter[status]=live&filter[-active]=1&q=knife');
    const { out } = await rendered();

    await click(out, '.ResourceTable-chip--status button');
    expect(lastFilter()).toEqual({ q: 'knife', '-active': '1' });

    await click(out, '.ResourceTable-clearFilters');
    expect(lastFilter()).toEqual({ q: 'knife' });
    expect(out).not.toHaveElement('.ResourceTable-filterTags');
  });

  test('a value removed from a typed list does not come back with the text still being typed', async () => {
    setUrl('filter[color]=red,blue');
    const { out } = await rendered(definitionWith({ color: { input: { type: 'text', multiple: true } } }));
    jest.useFakeTimers();

    out.setValue(item('color', 'input'), 'red,blue,gre');
    out.click('.ResourceTable-chip--color button');
    await jest.runAllTimersAsync();

    expect(lastFilter()).toEqual({ color: 'blue' });
  });

  test('a multiple filter toggles its values', async () => {
    const { out } = await rendered();

    await click(out, item('size', 'button[data-value=s]'));
    await click(out, item('size', 'button[data-value=m]'));
    expect(lastFilter()).toEqual({ size: 's,m' });

    await click(out, item('size', 'button[data-value=s]'));
    expect(lastFilter()).toEqual({ size: 'm' });
  });

  test('a required filter offers no way to clear it', async () => {
    const { out } = await rendered(definitionWith({ status: { required: true, default: 'live' } }));

    expect(lastFilter()).toEqual({ status: 'live' });
    expect(out).toHaveElement('.ResourceTable-chip--status');
    expect(out).not.toHaveElement(item('status', 'button[data-value=""]'));
    expect(out).not.toHaveElement('.ResourceTable-chip--status button');
    expect(out).not.toHaveElement('.ResourceTable-clearFilters');
  });

  test.each([
    ['email:x@y.z', 'filter[email]=a@b.c', 'overridden_by_search'],
    ['-is:active', 'filter[-active]=1', 'overridden_by_search'],
    ['is:active', 'filter[-active]=1', 'conflicts_with_search'],
  ])('the search "%s" marks the chip of %s: %s', async (search, filter, note) => {
    setUrl(`${filter}&q=${search}`);
    const { out } = await rendered();

    expect(out).toHaveElementAttr('.ResourceTable-chipText', 'title', text(`admin.resource.table.${note}`));
  });

  test('a relationship filter offers "Any" and the related records but those it excludes', async () => {
    const { out, table } = await rendered(definitionWith({ owner: { exclude: (model) => model.id() === '7' } }));
    await table.bar!.relationOptions('owner', 'owners').loadItems();
    out.redraw();

    expect(out.find(item('owner', 'button[data-value]')).map((button: Element) => button.getAttribute('data-value'))).toEqual(['', '8']);

    await click(out, item('owner', 'button[data-value="8"]'));

    expect(lastFilter()).toEqual({ owner: '8' });
  });

  test('Enter in the search of a relationship filter sends it at once, and once', async () => {
    const { out } = await rendered();
    jest.useFakeTimers();

    out.setValue(item('owner', 'input'), 'kni');
    out.trigger(item('owner', 'input'), 'keydown', { key: 'Enter' });
    expect(requests('owners')).toEqual([]);
    await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY - 1);
    expect(requests('owners')).toEqual([{ page: { offset: 0, limit: 20 }, filter: { q: 'kni' } }]);
    await jest.advanceTimersByTimeAsync(1);
    expect(requests('owners')).toHaveLength(1);
  });

  test('the settings menu sorts the list, for phones', async () => {
    const { out } = await rendered();

    out.first('.ResourceTable-sortItem select').value = '-name';
    out.trigger('.ResourceTable-sortItem select', 'change');

    expect(requests('gadgets').at(-1).sort).toBe('-name');
  });

  describe('the open filter menu', () => {
    let root: HTMLElement;
    let answers: { resolve: (value: unknown) => void; reject: (error: unknown) => void }[];

    const control = (key: string, selector: string) => root.querySelector<HTMLElement>(item(key, selector))!;
    const record = (id: string) => control('owner', `button[data-value="${id}"]`);
    const more = () => control('owner', '.ResourceTable-filterMore');
    const retry = () => control('owner', '.ResourceTable-filterRetry');
    const focused = () => (document.activeElement as HTMLElement).dataset.value;

    beforeEach(() => {
      const answer = find.getMockImplementation()!;
      answers = [];
      find.mockImplementation((type: string) =>
        type === 'owners' ? new Promise((resolve, reject) => answers.push({ resolve, reject })) : answer(type)
      );

      // In the document, because detached elements can't take focus.
      root = document.body.appendChild(document.createElement('div'));
    });

    afterEach(() => {
      m.mount(root, null);
      root.remove();
    });

    async function openMenu(definition = new ResourceDefinition<Gadget>('gadgets')) {
      m.mount(root, { view: () => m(ResourceTable as any, { definition }) });
      await nextFrame();
      root.querySelector<HTMLElement>('.ResourceTable-filterPanel .Dropdown-toggle')!.click();
      await nextFrame();
    }

    async function respond(ids: string[], next: boolean = false) {
      answers.at(-1)!.resolve(results(ids.map(owner), next ? { next: '…' } : {}));
      await nextFrame();
    }

    async function fail() {
      answers.at(-1)!.reject(requestError());
      await nextFrame();
    }

    async function press(button: HTMLElement) {
      button.focus();
      button.click();
      await nextFrame();
    }

    test.each([
      ['the last page', false],
      ['a page with more to follow', true],
    ])('"Load more" that brings %s moves the focus to the first record it brought', async (_, next) => {
      await openMenu();
      await respond(['7', '8'], true);

      await press(more());
      await respond(['9', '10'], next);

      expect(focused()).toBe('9');
    });

    test('"Load more" moves the focus past a picked record it brought', async () => {
      setUrl('filter[owner]=9');
      owner('9');
      await openMenu(definitionWith({ owner: { input: { type: 'relation', related: 'owners', multiple: true } } }));
      await respond(['7', '8'], true);

      await press(more());
      await respond(['9', '10'], true);

      expect(focused()).toBe('10');
    });

    test('"Load more" that fails moves the focus to "Retry", and that to the first record it brings', async () => {
      await openMenu();
      await respond(['7', '8'], true);

      await press(more());
      await fail();
      expect(document.activeElement).toBe(retry());

      await press(retry());
      await respond(['9']);
      expect(focused()).toBe('9');
    });

    test('a second press on "Load more" leaves the menu open and sends no other request', async () => {
      await openMenu();
      await respond(['7'], true);

      await press(more());
      await press(more());

      expect(answers).toHaveLength(2);
      expect(root.querySelector('.ResourceTable-filterPanel.open')).not.toBeNull();
    });

    test('keeps the focus on a choice when records arrive above it', async () => {
      await openMenu();
      control('size', 'button[data-value=s]').focus();

      await respond(['7', '8', '9']);

      expect(record('9')).not.toBeNull();
      expect(focused()).toBe('s');
    });

    test('keeps the focus on a picked record that moves up, and in the filter when an unpicked one goes', async () => {
      setUrl('filter[owner]=7');
      owner('7');
      await openMenu(definitionWith({ owner: { input: { type: 'relation', related: 'owners', multiple: true } } }));
      await respond(['8', '9']);

      await press(record('9'));
      expect(focused()).toBe('9');

      await press(record('7'));
      expect(record('7')).toBeNull();
      expect(focused()).toBe('8');
    });

    test("keeps the focus in an extension's `ItemList` item when another comes above it", async () => {
      const names = ['help'];
      jest
        .spyOn(ResourceFilterBar.prototype, 'relationMenuItems')
        .mockImplementation(() => names.reduce((items, name) => items.add(name, m('input', { name })), new ItemList<Mithril.Children>()).toArray());
      await openMenu();
      control('owner', '[name=help]').focus();

      names.unshift('news');
      await respond([]);

      expect(document.activeElement).toBe(control('owner', '[name=help]'));
    });

    describe('that scrolls', () => {
      const ROW = 40;
      const HEIGHT = 200;
      const top = (element: Element) => element.getBoundingClientRect().top;
      let menu: HTMLElement;

      // jsdom has no layout: every item is a row of the menu, which shows five of them.
      beforeEach(async () => {
        jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
          const row = this.closest('.Dropdown-menu > li');
          const y = row ? Array.from(row.parentElement!.children).indexOf(row) * ROW - row.parentElement!.scrollTop : 0;

          return { top: y, bottom: y + (row ? ROW : HEIGHT) } as DOMRect;
        });
        Element.prototype.scrollIntoView = function () {
          menu.scrollTop += Math.min(top(this), 0) + Math.max(top(this) + ROW - HEIGHT, 0);
        };

        await openMenu();
        menu = root.querySelector<HTMLElement>('.ResourceTable-filterPanel .Dropdown-menu')!;
      });

      afterEach(() => {
        delete (Element.prototype as Partial<Element>).scrollIntoView;
      });

      function focusAt(y: number, control: HTMLElement) {
        control.focus();
        menu.scrollTop += top(control) - y;
      }

      test('brings the focused choice back into view when records push it out', async () => {
        const choice = control('size', 'button[data-value=s]');
        focusAt(80, choice);

        await respond(['1', '2', '3', '4', '5', '6']);

        expect(top(choice)).toBe(HEIGHT - ROW);
      });

      test('does not scroll back to a focused choice that was scrolled away', async () => {
        focusAt(HEIGHT + ROW, control('size', 'button[data-value=s]'));
        const { scrollTop } = menu;

        await respond(['7', '8', '9']);

        expect(menu.scrollTop).toBe(scrollTop);
      });

      test('does not scroll past the records that "Load more" brings', async () => {
        await respond(['1', '2', '3', '4', '5'], true);
        focusAt(HEIGHT - ROW, more());
        const { scrollTop } = menu;

        await press(more());
        await respond(['6', '7'], true);

        expect(menu.scrollTop).toBe(scrollTop);
      });
    });

    test('keeps any kind of item that an extension adds to a relationship filter', async () => {
      const original = ResourceFilterBar.prototype.relationMenuItems;
      jest.spyOn(ResourceFilterBar.prototype, 'relationMenuItems').mockImplementation(function (this: ResourceFilterBar, key, spec) {
        return ['plain text', null, ...original.call(this, key, spec), [m('i', 'one'), m('b', 'two')], m(ColorPreviewInput, { value: '' })];
      });

      await openMenu();
      await respond(['7']);

      const texts = Array.from(root.querySelectorAll('.ResourceTable-filterPanel .Dropdown-menu > li'), (row) => row.textContent);
      expect(texts).toEqual(expect.arrayContaining(['plain text', 'Owner 7', 'onetwo']));
      expect(control('owner', '.ColorInput')).not.toBeNull();
    });
  });
});
