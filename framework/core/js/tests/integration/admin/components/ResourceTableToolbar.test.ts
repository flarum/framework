import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import AutocompleteDropdown from '../../../../src/common/components/AutocompleteDropdown';
import ColorPreviewInput from '../../../../src/common/components/ColorPreviewInput';
import ResourceFilterBar from '../../../../src/admin/components/resource/ResourceFilterBar';
import ResourceTable from '../../../../src/admin/components/resource/ResourceTable';
import Model from '../../../../src/common/Model';
import EmailGambit from '../../../../src/common/query/users/EmailGambit';
import { BooleanGambit } from '../../../../src/common/query/IGambit';
import ColumnPreferences from '../../../../src/common/resource/ColumnPreferences';
import ViewPreferences from '../../../../src/common/resource/ViewPreferences';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import RelationInput from '../../../../src/common/resource/inputs/RelationInput';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import { patchFilter } from '../../../../src/common/resource/fieldsFromDescriptor';
import type { Filter } from '../../../../src/common/resource/types';
import type Mithril from 'mithril';
import ItemList from '../../../../src/common/utils/ItemList';
import { bootAdmin, descriptor, fd, requestError, schemaDocument } from '../../../unit/common/resource/fixtures';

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

class KeepActive extends ResourceDefinition<Gadget> {
  filters(): ItemList<Filter> {
    const filters = super.filters();

    patchFilter(filters, 'active', { hideWhenSearchable: false });

    return filters;
  }
}

class ColorList extends ResourceDefinition<Gadget> {
  filters(): ItemList<Filter> {
    const filters = super.filters();

    patchFilter(filters, 'color', { input: { type: 'text', multiple: true } });

    return filters;
  }
}

const gadgets = descriptor([fd('name', 'string', { sortable: true }), fd('active', 'boolean')], {
  endpoint: '/gadgets',
  sorts: ['name'],
  filters: [
    { key: 'status', kind: 'enum', enum: ['draft', 'live'] },
    { key: 'active', kind: 'boolean' },
    { key: 'owner', kind: 'relationship', related: 'owners' },
    { key: 'email', kind: 'string' },
    { key: 'color', kind: 'string' },
    { key: 'size', kind: 'enum', enum: ['s', 'm'] },
  ],
});

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
// A redraw that a component asks for runs in the next frame.
const nextFrame = () => new Promise((resolve) => setTimeout(resolve, 50));

const chipText = (label: string, value: string) => app.translator.trans('core.admin.resource.table.filter_label', { label, value }, true);
const no = () => app.translator.trans('core.lib.resource.filter.no', {}, true);
const rangeValue = (from: string, to: string) => app.translator.trans('core.lib.resource.filter.range_value', { from, to }, true);
const rangeOpen = () => app.translator.trans('core.lib.resource.filter.range_open', {}, true);

function results(models: Model[], meta: Record<string, unknown> = {}) {
  return Object.assign([...models], { payload: { data: [], meta, links: {} } });
}

describe('ResourceTable toolbar', () => {
  let find: jest.Mock<any>;
  let owners: Model[];

  function lastParams(type: string = 'gadgets'): Record<string, any> {
    return (find.mock.calls.filter(([t]) => t === type).at(-1) as any)[1];
  }

  function urlQuery(): URLSearchParams {
    return new URLSearchParams(window.location.hash.split('?', 2)[1] ?? '');
  }

  beforeAll(() => {
    bootAdmin();
    app.store.models.gadgets = Gadget;
    app.store.models.owners = Owner;
  });

  beforeEach(async () => {
    clearDescriptorCache();
    window.history.replaceState(null, '', '/admin#/gadgets');
    app.request = jest.fn(() => Promise.resolve(schemaDocument(gadgets, 'gadgets'))) as any;
    await new ResourceDefinition('gadgets').load();

    const gadget = app.store.pushObject<Gadget>({ type: 'gadgets', id: '1', attributes: { name: 'G1' } } as any)!;
    owners = ['7', '8'].map((id) => app.store.pushObject({ type: 'owners', id, attributes: { name: `Owner ${id}` } } as any)!);

    find = jest.fn((type: string) => Promise.resolve(type === 'owners' ? results(owners) : results([gadget], { page: { total: 1 } })));
    jest.spyOn(app.store, 'find').mockImplementation(find as any);
    ColumnPreferences.clear();
    ViewPreferences.clear();
    window.localStorage.clear();
    (app.search.gambits.gambits as any).gadgets = [EmailGambit, ActiveGambit];
    // mithril-query's DOM (domino) has no layout.
    jest.spyOn(AutocompleteDropdown.prototype as any, 'updateMaxHeight').mockImplementation(() => {});
  });

  afterEach(() => {
    delete (app.search.gambits.gambits as any).gadgets;
    jest.restoreAllMocks();
  });

  async function rendered(attrs: Record<string, unknown> = {}) {
    const oninit = jest.spyOn(ResourceTable.prototype, 'oninit');
    const out = mq(ResourceTable, { definition: new ResourceDefinition<Gadget>('gadgets'), ...attrs });
    const table = oninit.mock.contexts[0] as ResourceTable<Gadget>;
    oninit.mockRestore();

    await flush();
    await flush();
    out.redraw();

    return { out, table };
  }

  async function settle(out: any) {
    await flush();
    await flush();
    out.redraw();
  }

  test('the table and its list state share one filters() build', async () => {
    const build = jest.spyOn(ResourceDefinition.prototype, 'filters');
    const { table } = await rendered();

    expect(build).toHaveBeenCalledTimes(1);
    expect(table.bar!.filters).toBe(table.list.filters());
  });

  test('the filter bar exists at the redraw after the descriptor loads, and the rows load redraws again', async () => {
    const barAtRedraw: boolean[] = [];
    let table: ResourceTable<Gadget> | null = null;
    const oninit = jest.spyOn(ResourceTable.prototype, 'oninit');
    jest.spyOn(m, 'redraw').mockImplementation((() => barAtRedraw.push(!!table?.bar)) as any);

    const out = mq(ResourceTable, { definition: new ResourceDefinition<Gadget>('gadgets') });
    table = oninit.mock.contexts[0] as ResourceTable<Gadget>;
    await flush();
    await flush();
    out.redraw();

    expect(barAtRedraw.length).toBeGreaterThanOrEqual(2);
    expect(barAtRedraw.every(Boolean)).toBe(true);
    expect(out).toHaveElement('.ResourceTable-filterPanel .Dropdown-toggle');
  });

  test('the filters are one "Filter" button whose panel has a labelled section per filter', async () => {
    const { out } = await rendered({ definition: new KeepActive('gadgets') });

    expect(out.find('.ResourceTable-toolbarView .ResourceTable-filterPanel')).toHaveLength(1);
    expect(out.first('.ResourceTable-filterPanel .Dropdown-toggle').textContent).toContain(
      app.translator.trans('core.admin.resource.table.filter_button', {}, true)
    );
    expect(out).not.toHaveElement('.ResourceTable-filterButtonLabel[data-count]');
    expect(out).toHaveElementAttr(
      '.ResourceTable-filterPanel .Dropdown-toggle',
      'aria-label',
      app.translator.trans('core.admin.resource.table.filter_toggle_label', { count: 0 }, true)
    );
    // Five described filters, then the gadgets' gambits as search filter chips.
    expect(out.find('.ResourceTable-filterPanel .ResourceTable-filterGroup')).toHaveLength(6);
    expect(out.find('.ResourceTable-filterPanel .ResourceTable-filterGroup').at(-1).className).toContain('ResourceTable-filterGroup--search');
    expect(out.first('.ResourceTable-filterGroup--status .ResourceTable-filterGroupLabel').textContent).toBe('Status');
    expect(out.find('.ResourceTable-filterGroupItem--status button')).toHaveLength(3);
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--status.active button[data-value=""]');
    expect(out.find('.ResourceTable-filterGroupItem--active button[data-value]').map((button: any) => button.getAttribute('data-value'))).toEqual([
      '',
      '1',
      '0',
    ]);
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--color .ResourceTable-filterControl input');

    out.click('.ResourceTable-filterGroupItem--status button[data-value=live]');
    await settle(out);

    expect(lastParams()).toMatchObject({ filter: { status: 'live' }, page: { offset: 0 } });
    expect(out).toHaveElement('.ResourceTable-filterPanel .Dropdown-toggle.is-active');
    expect(out).toHaveElementAttr('.ResourceTable-filterButtonLabel', 'data-count', '1');
    expect(out).toHaveElementAttr(
      '.ResourceTable-filterPanel .Dropdown-toggle',
      'aria-label',
      app.translator.trans('core.admin.resource.table.filter_toggle_label', { count: 1 }, true)
    );
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--status.active button[data-value=live]');
  });

  test('the search is a labelled core Input, wrapped in the gambit autocomplete when the type has gambits', async () => {
    const { out } = await rendered();

    expect(out).toHaveElement('.ResourceTable-toolbarView .AutocompleteDropdown .Input input.ResourceTable-search[type=search]');
    expect(out).toHaveElement('.ResourceTable-searchGroup label.visually-hidden[for="ResourceTable-search-gadgets"]');
  });

  test('one toolbar row: search and Filter left; refresh and settings right; no filter tags without a filter', async () => {
    const { out } = await rendered();

    expect(out.find('.ResourceTable-toolbar')).toHaveLength(1);
    expect(out).toHaveElement('.ResourceTable-toolbarView .ResourceTable-searchGroup');
    expect(out).toHaveElement('.ResourceTable-toolbarView .ResourceTable-filterPanel');
    expect(out).toHaveElement('.ResourceTable-toolbarActions .ResourceTable-refresh');
    expect(out).toHaveElement('.ResourceTable-toolbarActions .ResourceTable-settings');
    expect(out).not.toHaveElement('.ResourceTable-filterTags');
  });

  test('boolean "No" is sent as the negated key and round-trips through the URL', async () => {
    const { out } = await rendered({ definition: new KeepActive('gadgets') });

    out.click('.ResourceTable-filterGroupItem--active button[data-value="0"]');
    await settle(out);

    expect(lastParams().filter).toEqual({ '-active': '1' });
    expect(urlQuery().get('filter[-active]')).toBe('1');
    expect(urlQuery().get('filter[active]')).toBeNull();

    out.click('.ResourceTable-filterGroupItem--active button[data-value="1"]');
    await settle(out);

    expect(lastParams().filter).toEqual({ active: '1' });

    window.history.replaceState(null, '', '/admin#/gadgets?filter%5B-active%5D=1');
    const reloaded = (await rendered({ definition: new KeepActive('gadgets') })).out;

    expect(lastParams().filter).toEqual({ '-active': '1' });
    expect(reloaded).toContainRaw(chipText('Active', no()));
    expect(reloaded).toHaveElement('.ResourceTable-filterGroupItem--active.active button[data-value="0"]');
  });

  test('by default every filter that a gambit of the same key covers is left out; uncovered ones stay', async () => {
    const { out } = await rendered();

    expect(out).not.toHaveElement('.ResourceTable-filterGroup--email');
    expect(out).not.toHaveElement('.ResourceTable-filterGroup--active');
    expect(out).toHaveElement('.ResourceTable-filterGroup--status');
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--color .ResourceTable-filterControl input');
  });

  test("hideWhenSearchable: false keeps a covered filter's dropdown", async () => {
    const { out, table } = await rendered();

    expect(out).not.toHaveElement('.ResourceTable-filterGroup--active');

    table.bar!.filters.get('active').hideWhenSearchable = false;
    out.redraw();

    expect(out).toHaveElement('.ResourceTable-filterGroup--active');
    expect(out).not.toHaveElement('.ResourceTable-filterGroup--email');
  });

  test('active filters show as tags under the toolbar; one can be removed, "Clear filters" removes all', async () => {
    window.history.replaceState(null, '', '/admin#/gadgets?filter%5Bstatus%5D=live&filter%5B-active%5D=1&q=knife');

    const { out } = await rendered();

    expect(out).not.toHaveElement('.ResourceTable-filterTags .ResourceTable-chip--email');
    expect(out.find('.ResourceTable-filterTags .ResourceTable-chip')).toHaveLength(2);
    expect(out).toContainRaw(chipText('Status', 'live'));
    expect(out).toContainRaw(chipText('Active', no()));
    expect(out).toHaveElementAttr(
      '.ResourceTable-chip--status button',
      'aria-label',
      app.translator.trans('core.admin.resource.table.remove_filter_label', { label: 'Status' }, true)
    );

    out.click('.ResourceTable-chip--status button');
    await settle(out);

    expect(lastParams().filter).toEqual({ q: 'knife', '-active': '1' });
    expect(out.find('.ResourceTable-chip')).toHaveLength(1);

    out.click('.ResourceTable-clearFilters');
    await settle(out);

    expect(lastParams().filter).toEqual({ q: 'knife' });
    expect(out).not.toHaveElement('.ResourceTable-chip');
    expect(out).not.toHaveElement('.ResourceTable-clearFilters');
    expect(out).not.toHaveElement('.ResourceTable-filterTags');
  });

  test('removing a chip drops the text still being typed into its filter', async () => {
    window.history.replaceState(null, '', '/admin#/gadgets?filter%5Bcolor%5D=ab');

    const { out } = await rendered();
    const input = '.ResourceTable-filterGroupItem--color input';

    jest.useFakeTimers();

    try {
      out.setValue(input, 'abc');
      out.click('.ResourceTable-chip--color button');
      await jest.advanceTimersByTimeAsync(0);
      out.redraw();

      expect(out.first(input).value).toBe('');

      await jest.runAllTimersAsync();
      out.redraw();

      expect(lastParams()).not.toHaveProperty('filter.color');
      expect(out).not.toHaveElement('.ResourceTable-chip--color');
    } finally {
      jest.useRealTimers();
    }
  });

  test('a value removed from a typed list does not come back with the text still being typed', async () => {
    window.history.replaceState(null, '', '/admin#/gadgets?filter%5Bcolor%5D=red,blue');

    const { out } = await rendered({ definition: new ColorList('gadgets') });

    jest.useFakeTimers();

    try {
      out.setValue('.ResourceTable-filterGroupItem--color input', 'red,blue,gre');
      out.click('.ResourceTable-chip--color button');
      await jest.runAllTimersAsync();
      out.redraw();

      expect(lastParams().filter).toEqual({ color: 'blue' });
      expect(out.find('.ResourceTable-chip--color')).toHaveLength(1);
    } finally {
      jest.useRealTimers();
    }
  });

  test('a gambit in the search marks the chip of the same key overridden', async () => {
    window.history.replaceState(null, '', '/admin#/gadgets?filter%5Bemail%5D=a%40b.c&q=email%3Ax%40y.z');

    const { out } = await rendered();

    expect(out).toHaveElement('.ResourceTable-chip--email.ResourceTable-chip--overridden');
    expect(out).toHaveElementAttr(
      '.ResourceTable-chip--email .ResourceTable-chipText',
      'title',
      app.translator.trans('core.admin.resource.table.overridden_by_search', {}, true)
    );
  });

  test('a negated gambit overrides the chip that sends the same negated key', async () => {
    window.history.replaceState(null, '', '/admin#/gadgets?filter%5B-active%5D=1&q=-is%3Aactive');

    const { out } = await rendered();

    expect(out).toHaveElement('.ResourceTable-chip--active.ResourceTable-chip--overridden');
    expect(out).not.toHaveElement('.ResourceTable-chip--active.ResourceTable-chip--conflict');
  });

  test('a gambit of the opposite sign marks the chip as conflicting, not overridden', async () => {
    window.history.replaceState(null, '', '/admin#/gadgets?filter%5B-active%5D=1&q=is%3Aactive');

    const { out } = await rendered();

    expect(out).toHaveElement('.ResourceTable-chip--active.ResourceTable-chip--conflict');
    expect(out).not.toHaveElement('.ResourceTable-chip--active.ResourceTable-chip--overridden');
    expect(out).toHaveElementAttr(
      '.ResourceTable-chip--active .ResourceTable-chipText',
      'title',
      app.translator.trans('core.admin.resource.table.conflicts_with_search', {}, true)
    );
  });

  test('a relationship menu whose records failed to load shows an error row with Retry', async () => {
    const { out, table } = await rendered();
    const options = table.bar!.relationOptions('owner', 'owners');

    const served = find.getMockImplementation()!;
    find.mockImplementation((type: string, ...rest: unknown[]) => (type === 'owners' ? Promise.reject(requestError()) : served(type, ...rest)));
    await options.loadItems().catch(() => {});
    find.mockImplementation(served);
    out.redraw();

    expect(options.failed).toBe(true);
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--owner .ResourceTable-filterError');
    expect(out).not.toHaveElement('.ResourceTable-filterGroupItem--owner .ResourceTable-filterMore');

    out.click('.ResourceTable-filterGroupItem--owner .ResourceTable-filterRetry');
    await settle(out);

    expect(options.failed).toBe(false);
    expect(out).not.toHaveElement('.ResourceTable-filterGroupItem--owner .ResourceTable-filterError');
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--owner button[data-value="8"]');
  });

  describe('a press on "Retry" or "Load more" in a relationship menu', () => {
    type Response = { ids: string[]; next?: boolean } | 'fails';
    let root: HTMLElement;
    let respond: (response: Response) => Promise<void>;

    const group = (selector: string) => root.querySelector<HTMLButtonElement>(`.ResourceTable-filterGroupItem--owner ${selector}`)!;
    const focused = () => (document.activeElement as HTMLElement).dataset.value;

    beforeEach(() => {
      const served = find.getMockImplementation()!;
      let answer: (response: Response) => void;

      find.mockImplementation((type: string, ...rest: unknown[]) => {
        if (type !== 'owners') return served(type, ...rest);

        return new Promise((resolve, reject) => {
          answer = (response) => {
            if (response === 'fails') return reject(requestError());

            const records = response.ids.map((id) => app.store.pushObject({ type: 'owners', id, attributes: { name: `Owner ${id}` } } as any)!);
            resolve(Object.assign(records, { payload: { links: response.next ? { next: '…' } : {} } }));
          };
        });
      });

      respond = async (response) => {
        answer(response);
        await nextFrame();
      };

      // In the document, because detached elements can't take focus.
      root = document.body.appendChild(document.createElement('div'));
    });

    afterEach(() => {
      m.mount(root, null);
      root.remove();
    });

    async function openedMenu(response: Response) {
      const definition = new ResourceDefinition<Gadget>('gadgets');
      m.mount(root, { view: () => m(ResourceTable as any, { definition }) });
      await nextFrame();

      root.querySelector<HTMLElement>('.ResourceTable-filterPanel .Dropdown-toggle')!.click();
      await nextFrame();
      await respond(response);
    }

    async function press(name: string) {
      const button = group(`.ResourceTable-filter${name}`);
      button.focus();
      button.click();
      await nextFrame();

      expect(document.activeElement).toBe(button);
      expect(group('.LoadingIndicator')).toBeTruthy();
    }

    test.each([
      ['the last page', false],
      ['a page with more to follow', true],
    ])('"Retry" that brings %s moves the focus to the first record it brought', async (_, next) => {
      await openedMenu('fails');

      await press('Retry');
      await respond({ ids: ['7', '8'], next });

      expect(focused()).toBe('7');
    });

    test('"Retry" that fails again keeps the focus', async () => {
      await openedMenu('fails');

      await press('Retry');
      await respond('fails');

      expect(document.activeElement).toBe(group('.ResourceTable-filterRetry'));
    });

    test.each([
      ['the last page', false],
      ['a page with more to follow', true],
    ])('"Load more" that brings %s moves the focus to the first record it brought', async (_, next) => {
      await openedMenu({ ids: ['7', '8'], next: true });

      await press('More');
      await respond({ ids: ['9', '10'], next });

      expect(focused()).toBe('9');
    });

    test('"Load more" that fails moves the focus to "Retry", whose records then get it', async () => {
      await openedMenu({ ids: ['7', '8'], next: true });

      await press('More');
      await respond('fails');

      expect(document.activeElement).toBe(group('.ResourceTable-filterRetry'));

      await press('Retry');
      await respond({ ids: ['9'] });

      expect(focused()).toBe('9');
    });

    test('"Load more" that brings nothing new moves the focus to the last record', async () => {
      await openedMenu({ ids: ['7', '8'], next: true });

      await press('More');
      await respond({ ids: ['8'] });

      expect(focused()).toBe('8');
    });

    test('a second press while it loads leaves the menu open and sends no other request', async () => {
      await openedMenu({ ids: ['7', '8'], next: true });

      await press('More');
      const sent = find.mock.calls.length;
      await press('More');

      expect(find).toHaveBeenCalledTimes(sent);
      expect(root.querySelector('.ResourceTable-filterPanel')!.classList).toContain('open');
    });
  });

  test('a search typed into a relationship menu shows that it is loading until its response arrives', async () => {
    const wait = (delay: number) => new Promise((resolve) => setTimeout(resolve, delay));
    const served = find.getMockImplementation()!;
    let respond!: () => void;

    find.mockImplementation((type: string, params: any) =>
      type === 'owners' && params.filter ? new Promise((resolve) => (respond = () => resolve(results([owners[1]])))) : served(type, params)
    );

    const definition = new ResourceDefinition<Gadget>('gadgets');
    const root = document.body.appendChild(document.createElement('div'));
    const group = (selector: string) => root.querySelector<HTMLElement>(`.ResourceTable-filterGroupItem--owner ${selector}`);
    m.mount(root, { view: () => m(ResourceTable as any, { definition }) });

    try {
      await nextFrame();
      root.querySelector<HTMLElement>('.ResourceTable-filterPanel .Dropdown-toggle')!.click();
      await nextFrame();
      expect(group('button[data-value="7"]')).not.toBeNull();
      expect(group('[role=status]')).toBeNull();

      const search = group('input[type=search]') as HTMLInputElement;
      search.value = '8';
      search.dispatchEvent(new Event('input'));
      await wait(RelationInput.SEARCH_DELAY);
      await nextFrame();

      expect(group('[role=status]')).not.toBeNull();

      respond();
      await nextFrame();

      expect(group('[role=status]')).toBeNull();
      expect(group('button[data-value="7"]')).toBeNull();
      expect(group('button[data-value="8"]')).not.toBeNull();
    } finally {
      m.mount(root, null);
      root.remove();
    }
  });

  describe('the keyboard focus in an open menu whose records change', () => {
    let root: HTMLElement;
    let answers: { resolve: (ids: string[], next?: boolean) => void; reject: (error: unknown) => void }[];

    class ManyOwners extends ResourceDefinition<Gadget> {
      filters(): ItemList<Filter> {
        const filters = super.filters();

        patchFilter(filters, 'owner', { input: { type: 'relation', related: 'owners', multiple: true } });

        return filters;
      }
    }

    /** Has a relationship filter above the one of the owners. */
    class TwoRelations extends ResourceDefinition<Gadget> {
      filters(): ItemList<Filter> {
        const filters = super.filters();

        patchFilter(filters, 'status', { input: { type: 'relation', related: 'owners' } });

        return filters;
      }
    }

    const group = (key: string, selector: string) =>
      root.querySelector<HTMLElement>(`.ResourceTable-filterPanel .ResourceTable-filterGroupItem--${key} ${selector}`)!;
    const owner = (id: string) => group('owner', `button[data-value="${id}"]`);

    beforeEach(() => {
      const served = find.getMockImplementation()!;
      answers = [];

      find.mockImplementation((type: string, ...rest: unknown[]) => {
        if (type !== 'owners') return served(type, ...rest);

        return new Promise((resolve, reject) => {
          answers.push({
            resolve: (ids, next) => {
              const records = ids.map((id) => app.store.pushObject({ type: 'owners', id, attributes: { name: `Owner ${id}` } } as any)!);
              resolve(Object.assign(records, { payload: { links: next ? { next: '…' } : {} } }));
            },
            reject,
          });
        });
      });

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
      await toggleMenu();
    }

    async function toggleMenu() {
      root.querySelector<HTMLElement>('.ResourceTable-filterPanel .Dropdown-toggle')!.click();
      await nextFrame();
    }

    async function load(ids: string[], next?: boolean) {
      answers.at(-1)!.resolve(ids, next);
      await nextFrame();
    }

    async function press(button: HTMLElement) {
      button.focus();
      button.click();
      await nextFrame();
    }

    test('stays on the choice of another filter when the records arrive above it', async () => {
      await openMenu();
      group('size', 'button[data-value=s]').focus();

      await load(Array.from({ length: 12 }, (_, index) => String(index + 1)));

      expect(owner('12')).not.toBeNull();
      expect((document.activeElement as HTMLElement).dataset.value).toBe('s');
    });

    test('stays on a record of a multiple filter that is picked and moves up in the list', async () => {
      await openMenu(new ManyOwners('gadgets'));
      await load(['7', '8']);

      await press(owner('8'));

      expect(owner('8').getAttribute('aria-pressed')).toBe('true');
      expect((document.activeElement as HTMLElement).dataset.value).toBe('8');
    });

    test('stays in the filter when an unpicked record is not among the loaded ones', async () => {
      window.history.replaceState(null, '', '/admin#/gadgets?filter%5Bowner%5D=7');
      await openMenu(new ManyOwners('gadgets'));
      await load(['8']);

      await press(owner('7'));

      expect(owner('7')).toBeNull();
      expect(document.activeElement).toBe(owner('8'));
    });

    describe('in a menu that scrolls', () => {
      const ROW = 40;
      const HEIGHT = 200;
      const top = (element: Element) => element.getBoundingClientRect().top;
      let choice: HTMLElement;
      let menu: HTMLElement;

      // jsdom has no layout: every item is a row of the menu, which shows five of them.
      beforeEach(async () => {
        jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
          const item = this.closest('.Dropdown-menu > li');
          const y = item ? Array.from(item.parentElement!.children).indexOf(item) * ROW - item.parentElement!.scrollTop : 0;

          return { top: y, bottom: y + (item ? ROW : HEIGHT) } as DOMRect;
        });
        Element.prototype.scrollIntoView = function () {
          menu.scrollTop += Math.min(top(this), 0) + Math.max(top(this) + ROW - HEIGHT, 0);
        };

        await openMenu();
        choice = group('size', 'button[data-value=s]');
        menu = choice.closest<HTMLElement>('.Dropdown-menu')!;
        choice.focus();
      });

      afterEach(() => {
        delete (Element.prototype as Partial<Element>).scrollIntoView;
      });

      function scrollTo(y: number, control: HTMLElement = choice) {
        menu.scrollTop += top(control) - y;
      }

      test('stays in view when the records arrive above it', async () => {
        scrollTo(80);

        await load(Array.from({ length: 12 }, (_, index) => String(index + 1)));

        expect(top(choice)).toBeGreaterThanOrEqual(0);
        expect(top(choice)).toBeLessThanOrEqual(HEIGHT - ROW);
      });

      test.each([
        ['out of view, when the records arrive above it', HEIGHT + ROW, ['7', '8', '9']],
        ['half out of view, when a redraw moves nothing', -ROW / 2, ['7']],
      ])('does not scroll back a choice that the admin scrolled %s', async (_, y, ids) => {
        scrollTo(y);
        const { scrollTop } = menu;

        await load(ids);

        expect(owner(ids[0])).not.toBeNull();
        expect(menu.scrollTop).toBe(scrollTop);
      });

      test('does not scroll when the page of a pressed "Load more" arrives', async () => {
        await load(['1', '2', '3', '4', '5'], true);
        const more = group('owner', '.ResourceTable-filterMore');
        scrollTo(HEIGHT - ROW, more);
        const { scrollTop } = menu;

        await press(more);
        await load(['6', '7'], true);

        expect(owner('6')).not.toBeNull();
        expect(menu.scrollTop).toBe(scrollTop);
      });

      test('keeps a "Load more" that is not loading in view when the records of another filter arrive above it', async () => {
        await openMenu(new TwoRelations('gadgets'));
        await load(['1'], true);
        const more = group('owner', '.ResourceTable-filterMore');
        menu = more.closest<HTMLElement>('.Dropdown-menu')!;
        more.focus();
        scrollTo(HEIGHT - ROW, more);

        answers.at(-2)!.resolve(['2', '3', '4']);
        await nextFrame();

        expect(group('status', 'button[data-value="2"]')).not.toBeNull();
        expect(top(more)).toBe(HEIGHT - ROW);
      });
    });

    describe('after a failed reload', () => {
      const status = () => group('owner', '[role=status]');
      const retry = () => group('owner', '.ResourceTable-filterRetry');

      async function reload() {
        group('owner', 'input[type=search]').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        await nextFrame();
      }

      async function fail() {
        answers.at(-1)!.reject(requestError());
        await nextFrame();
      }

      beforeEach(async () => {
        await openMenu();
        await load(['7', '8']);
        await reload();
        await fail();
      });

      test.each([
        ['replaces the focused record', () => load(['9']), '9'],
        ['fails', fail, '8'],
      ])(
        'opening the menu again shows no "Retry" that ignores a press, and the focus stays in the filter when the load %s',
        async (_, settle, id) => {
          await toggleMenu();
          await toggleMenu();

          expect(answers).toHaveLength(3);
          expect(retry()).toBeNull();
          expect(status()).not.toBeNull();

          owner('8').focus();
          await settle();

          expect(status()).toBeNull();
          expect(document.activeElement).toBe(owner(id));
        }
      );

      test('Enter in the search shows no "Retry" that ignores a press either', async () => {
        await reload();

        expect(answers).toHaveLength(3);
        expect(retry()).toBeNull();
        expect(status()).not.toBeNull();
      });
    });
  });

  test('"Retry" moves the focus to the first record it brought where an extension lists the items of a filter itself', async () => {
    const { table } = await rendered();
    const bar = table.bar!;
    const options = bar.relationOptions('owner', 'owners');
    const root = document.body.appendChild(document.createElement('div'));
    jest.spyOn(options, 'fetchPage').mockRejectedValueOnce(requestError());
    await options.loadItems();

    m.mount(root, { view: () => m('div', bar.menuItems('owner', bar.filters.get('owner'))) });

    try {
      const retry = root.querySelector<HTMLElement>('.ResourceTable-filterRetry')!;
      retry.focus();
      retry.click();
      await nextFrame();

      expect((document.activeElement as HTMLElement).dataset.value).toBe('7');
    } finally {
      m.mount(root, null);
      root.remove();
    }
  });

  describe('the items of an extension in the filter menu', () => {
    let root: HTMLElement;

    beforeEach(() => {
      root = document.body.appendChild(document.createElement('div'));
    });

    afterEach(() => {
      m.mount(root, null);
      root.remove();
    });

    async function mounted() {
      const definition = new ResourceDefinition<Gadget>('gadgets');
      m.mount(root, { view: () => m(ResourceTable as any, { definition }) });
      await nextFrame();
    }

    /** Loads the records of the relationship filters, which redraws the menu. */
    async function openMenu() {
      root.querySelector<HTMLElement>('.ResourceTable-filterPanel .Dropdown-toggle')!.click();
      await nextFrame();
    }

    test('stay among those of a relationship filter when its records arrive', async () => {
      const original = ResourceFilterBar.prototype.relationMenuItems;
      jest.spyOn(ResourceFilterBar.prototype, 'relationMenuItems').mockImplementation(function (this: ResourceFilterBar, key, spec) {
        return ['plain text', null, ...original.call(this, key, spec), [m('i', 'one'), m('b', 'two')], m(ColorPreviewInput, { value: '' })];
      });
      const texts = () => Array.from(root.querySelectorAll('.ResourceTable-filterPanel .Dropdown-menu > li'), (item) => item.textContent);
      await mounted();

      expect(texts()).toEqual(expect.arrayContaining(['plain text', 'onetwo']));
      expect(root.querySelector('.ResourceTable-filterGroupItem--owner .ColorInput')).not.toBeNull();

      await openMenu();

      expect(texts()).toEqual(expect.arrayContaining(['plain text', 'Owner 7', 'Owner 8', 'onetwo']));
    });

    describe('that it returns from an `ItemList`', () => {
      const items = (selector: string) => Array.from(root.querySelectorAll(`.ResourceTable-filterPanel .Dropdown-menu > li${selector}`));
      let names: string[];

      beforeEach(() => {
        names = ['note', 'help'];

        const original = ResourceFilterBar.prototype.menuItems;
        jest.spyOn(ResourceFilterBar.prototype, 'menuItems').mockImplementation(function (this: ResourceFilterBar, key, filter) {
          if (key !== 'owner') return original.call(this, key, filter);

          const items = new ItemList<Mithril.Children>();
          names.forEach((name) => items.add(name, m('span', name)));

          return items.toArray();
        });
      });

      test('have the class of their name', async () => {
        await mounted();

        expect(items('.item-note')).toHaveLength(1);
        expect(items('.item-help')[0].textContent).toBe('help');
      });

      test('keep their element when another one is added above them', async () => {
        await mounted();
        const help = items('.ResourceTable-filterGroupItem--owner').at(-1);

        names.unshift('news');
        await openMenu();

        expect(items('.ResourceTable-filterGroupItem--owner')).toHaveLength(3);
        expect(items('.ResourceTable-filterGroupItem--owner').at(-1)).toBe(help);
      });
    });
  });

  test('the settings menu holds the column toggles, "Export CSV" and the phone sort select', async () => {
    const { out } = await rendered();

    expect(out).toHaveElementAttr(
      '.ResourceTable-settings .Dropdown-toggle',
      'aria-label',
      app.translator.trans('core.admin.resource.table.settings_label', {}, true)
    );
    expect(out).toHaveElement('.ResourceTable-settings .ResourceTable-columnToggle input[name=name]');
    expect(out).toHaveElement('.ResourceTable-settings .ResourceTable-export');
    expect(out).toHaveElement('.ResourceTable-settings li.ResourceTable-sortItem select');
    expect(out).not.toHaveElement('.ResourceTable-toolbarView .ResourceTable-export');

    out.first('.ResourceTable-sortItem select').value = '-name';
    out.trigger('.ResourceTable-sortItem select', 'change');
    await settle(out);

    expect(lastParams()).toMatchObject({ sort: '-name' });
  });

  test('a relationship filter lists the related records, with "Any" first', async () => {
    const { out, table } = await rendered();

    await table.bar!.relationOptions('owner', 'owners').loadItems();
    out.redraw();

    expect(lastParams('owners')).toMatchObject({ page: { offset: 0 } });
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--owner .ResourceTable-filterSearch input[type=search]');
    expect(out.find('.ResourceTable-filterGroupItem--owner button[data-value]')).toHaveLength(3);

    out.click('.ResourceTable-filterGroupItem--owner button[data-value="8"]');
    await settle(out);

    expect(lastParams().filter).toEqual({ owner: '8' });
    expect(out).toContainRaw(chipText('Owner', 'Owner 8'));
    expect(out).toHaveElement('.ResourceTable-filterGroupItem--owner.active button[data-value="8"]');
  });

  test("Enter in a relationship filter's search sends it once", async () => {
    const { out } = await rendered();
    const input = '.ResourceTable-filterGroupItem--owner .ResourceTable-filterSearch input';
    jest.useFakeTimers();

    try {
      out.setValue(input, 'kni');
      out.trigger(input, 'keydown', { key: 'Enter' });
      await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);

      expect(find.mock.calls.filter(([type]) => type === 'owners')).toEqual([['owners', { page: { offset: 0, limit: 20 }, filter: { q: 'kni' } }]]);
    } finally {
      jest.useRealTimers();
    }
  });

  test("a relationship filter's exclude leaves records out of its menu", async () => {
    const { out, table } = await rendered();

    table.bar!.filters.get('owner').exclude = (model) => model.id() === '8';
    await table.bar!.relationOptions('owner', 'owners').loadItems();
    out.redraw();

    expect(out.find('.ResourceTable-filterGroupItem--owner button[data-value]')).toHaveLength(2);
    expect(out).not.toHaveElement('.ResourceTable-filterGroupItem--owner button[data-value="8"]');
  });

  describe('described filter options', () => {
    const widgets = descriptor(
      [
        fd('name', 'string', { sortable: true }),
        fd('secret', 'string', { sortable: true, ui: { hidden: true } }),
        fd('status', 'string', { constraints: { enum: ['draft', 'live'] }, enumLabels: { draft: 'Draft', live: 'Live' } }),
      ],
      {
        endpoint: '/widgets',
        sorts: ['name', 'secret'],
        filters: [
          { key: 'status', kind: 'enum', enum: ['draft', 'live'], multiple: true },
          { key: 'scope', kind: 'enum', enum: ['mine', 'all'], label: 'Scope', required: true, default: 'mine' },
          { key: 'joined', kind: 'date', range: true, label: 'Joined' },
          { key: 'posts', kind: 'number', range: true },
        ],
      }
    );

    async function widgetTable() {
      app.store.models.widgets = Gadget;
      clearDescriptorCache('widgets');
      find.mockImplementation(((type: string) =>
        Promise.resolve(type === 'resource-schemas' ? { payload: schemaDocument(widgets, 'widgets') } : results([], { page: { total: 0 } }))) as any);

      return rendered({ definition: new ResourceDefinition<Gadget>('widgets') });
    }

    const widgetParams = () => lastParams('widgets');

    test('a multiple filter toggles values into a comma list, one chip per value with its label', async () => {
      const { out } = await widgetTable();

      out.click('.ResourceTable-filterGroupItem--status button[data-value=draft]');
      await settle(out);
      out.click('.ResourceTable-filterGroupItem--status button[data-value=live]');
      await settle(out);

      expect(widgetParams().filter).toMatchObject({ status: 'draft,live' });
      expect(out.find('.ResourceTable-chip--status')).toHaveLength(2);
      expect(out).toContainRaw(chipText('Status', 'Draft'));

      out.click('.ResourceTable-chip--status button');
      await settle(out);

      expect(widgetParams().filter).toMatchObject({ status: 'live' });
    });

    test('a required filter has its default, no "Any", no remove button, and survives "Clear filters"', async () => {
      const { out } = await widgetTable();

      expect(widgetParams().filter).toEqual({ scope: 'mine' });
      expect(out).toHaveElement('.ResourceTable-filterGroup--scope');
      expect(out).not.toHaveElement('.ResourceTable-filterGroupItem--scope button[data-value=""]');
      expect(out).toHaveElement('.ResourceTable-chip--scope.ResourceTable-chip--required');
      expect(out).not.toHaveElement('.ResourceTable-chip--scope button');
      expect(out).not.toHaveElement('.ResourceTable-clearFilters');

      out.click('.ResourceTable-filterGroupItem--status button[data-value=draft]');
      await settle(out);
      out.click('.ResourceTable-clearFilters');
      await settle(out);

      expect(widgetParams().filter).toEqual({ scope: 'mine' });
    });

    test('a range filter reads "from – …" on its chip and is sent as from..to', async () => {
      window.history.replaceState(null, '', '/admin#/widgets?filter%5Bjoined%5D=2024-01-01..&filter%5Bposts%5D=..10');

      const { out } = await widgetTable();

      expect(widgetParams().filter).toEqual({ scope: 'mine', joined: '2024-01-01..', posts: '..10' });
      expect(out).toContainRaw(chipText('Joined', rangeValue('2024-01-01', rangeOpen())));
      expect(out).toContainRaw(chipText('Posts', rangeValue(rangeOpen(), '10')));
    });

    test('a ui.hidden column starts hidden until the user shows it', async () => {
      const { out, table } = await widgetTable();

      expect(out).not.toHaveElement('th[data-column-name=secret]');
      expect(out).toHaveElement('.ResourceTable-columnToggle input[name=secret]:not([checked])');

      table.toggleColumn('secret', true);
      out.redraw();

      expect(out).toHaveElement('th[data-column-name=secret]');
      expect(ColumnPreferences.load('widgets').get('secret')).toBe(true);
    });
  });
});
