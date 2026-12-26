import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import Select from '../../../../src/common/components/Select';
import Model from '../../../../src/common/Model';
import Stream from '../../../../src/common/utils/Stream';
import { clearDescriptorCache, isSearchableType } from '../../../../src/common/resource/descriptor';
import { defaultFilterInputs } from '../../../../src/common/resource/inputs/defaults';
import InputFactory from '../../../../src/common/resource/inputs/InputFactory';
import RelationInput from '../../../../src/common/resource/inputs/RelationInput';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceForm from '../../../../src/common/resource/ResourceForm';
import { rangeLabel } from '../../../../src/common/resource/inputs/filterValues';
import {
  defaultFilterResolvers,
  defaultInputResolvers,
  formatRange,
  parseRange,
  relatedRecordLabel,
  resolveFilterInput,
  resolveInput,
} from '../../../../src/common/resource/resolvers';
import ItemList from '../../../../src/common/utils/ItemList';
import type { FieldDescriptor, InputContext, InputResolver, InputSpec } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, requestError, schemaDocument } from './fixtures';

class Thing extends Model {}

const things = descriptor([fd('title', 'string', { constraints: { maxLength: 120 } }), fd('color', 'string')]);

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

function loadedThings(): Promise<ResourceDefinition> {
  app.request = jest.fn(() => Promise.resolve(schemaDocument(things))) as any;

  return new ResourceDefinition('things').load();
}

const model = (id: string) => ({ id: () => id, attribute: () => `Item ${id}` }) as any;

const childSkeleton = (element: Element) => Array.from(element.children, (child) => `${child.localName}.${child.className}`);

function expectCoreSelectMarkup(out: any) {
  const coreSelect: Element = mq(Select, { options: { a: 'A' } }).first('*');
  const wrapper: Element = out.first(`${coreSelect.localName}.${coreSelect.className}`);

  expect(childSkeleton(wrapper)).toEqual(childSkeleton(coreSelect));
}

afterEach(() => jest.restoreAllMocks());

describe('InputFactory', () => {
  beforeAll(() => bootAdmin());

  test('renders a registered type through its renderer', () => {
    const factory = new InputFactory().register('swatch', (spec: InputSpec, ctx: InputContext) =>
      m('div.Swatch', { 'data-name': ctx.name }, spec.size)
    );
    const vnode = factory.render({ type: 'swatch', size: 'big' }, { name: 'color', stream: Stream('') }) as any;

    expect(vnode.tag).toBe('div');
    expect(vnode.attrs['data-name']).toBe('color');
  });

  test('register() replaces an existing renderer', () => {
    const factory = new InputFactory().register('swatch', () => 'first').register('swatch', () => 'second');

    expect(factory.render({ type: 'swatch' }, { name: 'color', stream: Stream('') })).toBe('second');
  });

  test('unregister() removes a renderer; a missing one is a no-op', () => {
    const factory = new InputFactory().register('text', () => 'custom');

    factory.unregister('text');

    expect(factory.has('text')).toBe(false);
    expect(() => factory.unregister('missing')).not.toThrow();
  });

  test('unregistered types fall back to FormGroup', () => {
    const out = mq({
      view: () => new InputFactory().render({ type: 'text' }, { name: 'title', label: 'Title', required: true, stream: Stream('Knife') }),
    });

    expect(out).toHaveElement('.Form-group input[name=title][required]');
    expect(out).toContainRaw('Title');
  });
});

describe('default filter inputs', () => {
  beforeAll(() => bootAdmin());

  const filters = new InputFactory(defaultFilterInputs());

  test('tri-state offers any / yes / no in that order', () => {
    const out = mq({ view: () => filters.render({ type: 'tri-state' }, { name: 'active', label: 'Active', stream: Stream('') }) });

    expect(out.find('option').map((o: any) => o.getAttribute('value'))).toEqual(['', '1', '0']);
    expect(out).toHaveElementAttr('select[name=active]', 'aria-label', 'Active');
  });

  test('relation bridges the id-valued stream to a single picker', () => {
    const vnode = filters.render({ type: 'relation', related: 'categories', display: 'title' }, { name: 'category', stream: Stream('') }) as any;

    expect(vnode.tag).toBe(RelationInput);
    expect(vnode.attrs).toMatchObject({ type: 'categories', multiple: false, nullable: true, display: 'title' });
  });

  test('enum offers any first, then the choices in order', () => {
    const out = mq({
      view: () =>
        filters.render(
          {
            type: 'enum',
            choices: [
              ['1', 'One'],
              ['0', 'Zero'],
            ],
          },
          { name: 'level', label: 'Level', stream: Stream('') }
        ),
    });

    expect(out.find('option').map((o: any) => o.getAttribute('value'))).toEqual(['', '1', '0']);
    expectCoreSelectMarkup(out);
  });

  test('types without a renderer fall back to a bare input, not a FormGroup', async () => {
    const definitionFilters = (await loadedThings()).filterInputs();
    const out = mq({ view: () => definitionFilters.render({ type: 'date', debounce: false }, { name: 'from', label: 'From', stream: Stream('') }) });

    expect(out).toHaveElement('input[name=from][type=date][aria-label=From]');
    expect(out).not.toHaveElement('.Form-group');
    expect(out).not.toHaveElement('input[debounce]');
  });

  test('a relation filter from the URL fetches its model once, so the active filter shows', async () => {
    app.store.models.categories = Thing;
    const find = jest.fn(() =>
      Promise.resolve().then(() => app.store.pushPayload({ data: { type: 'categories', id: '5', attributes: { name: 'Drills' } } }))
    );
    jest.spyOn(app.store, 'find').mockImplementation(find as any);

    const stream = Stream('5');
    const render = () => filters.render({ type: 'relation', related: 'categories' }, { name: 'category', stream }) as any;

    expect(render().attrs.stream()).toBeNull();
    expect(render().attrs.stream()).toBeNull();
    await flush();

    expect(find).toHaveBeenCalledTimes(1);
    expect(find).toHaveBeenCalledWith('categories', '5');
    expect(render().attrs.stream()?.id()).toBe('5');
  });

  test('text types render a bare input labelled by placeholder', () => {
    const out = mq({ view: () => filters.render({ type: 'text' }, { name: 'brand', label: 'Brand', stream: Stream('') }) });

    expect(out).toHaveElementAttr('input[name=brand]', 'placeholder', 'Brand');
  });
});

describe('form input factories', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  beforeEach(() => {
    clearDescriptorCache();
    app.request = jest.fn(() => Promise.resolve(schemaDocument(things))) as any;
  });

  class ThingDefinition extends ResourceDefinition<Thing> {
    constructor() {
      super('things');
    }

    inputResolvers(): ItemList<InputResolver> {
      return super.inputResolvers().add('color', (d) => (d.name === 'color' ? { input: { type: 'swatch' } } : null), 100);
    }

    formInputs(): InputFactory {
      return super.formInputs().register('swatch', (_spec, ctx) => m('div.Swatch', { 'data-name': ctx.name }));
    }
  }

  test('the definition registers types for all its forms', async () => {
    const out = mq(ResourceForm, { definition: new ThingDefinition(), model: null });

    await flush();
    out.redraw();

    expect(out).toHaveElement('.ResourceForm-field--color .Swatch');
    expect(out).toHaveElement('input[name=title]');
  });

  test('fields() builds the resolver list once per pass, whatever the field count', async () => {
    const definition = await new ThingDefinition().load();
    const resolvers = jest.spyOn(definition, 'inputResolvers');

    const fields = definition.fields();

    expect(resolvers).toHaveBeenCalledTimes(1);
    expect(fields.get('color').input).toEqual({ type: 'swatch' });
    expect(fields.get('title').input).toMatchObject({ type: 'text' });
  });

  test('fieldInput() can decide a field outright and defer the rest to the resolvers', async () => {
    class OverrideDefinition extends ResourceDefinition<Thing> {
      fieldInput(d: FieldDescriptor) {
        return d.name === 'title' ? { input: { type: 'textarea' as const } } : super.fieldInput(d);
      }
    }

    const fields = (await new OverrideDefinition('things').load()).fields();

    expect(fields.get('title').input).toEqual({ type: 'textarea' });
  });

  test('the inputs attr replaces the factory for one form', async () => {
    const inputs = (await new ThingDefinition().load()).formInputs().register('text', (_spec, ctx) => m('div.Custom', { 'data-name': ctx.name }));
    const out = mq(ResourceForm, { definition: new ThingDefinition(), model: null, inputs });

    await flush();
    out.redraw();

    expect(out).toHaveElement('.ResourceForm-field--title .Custom');
    expect(out).not.toHaveElement('input[name=title]');
  });
});

describe('RelationInput', () => {
  beforeAll(() => bootAdmin());

  test('Enter in the search box searches at once and does not submit the form', async () => {
    const find = jest.fn(() => Promise.resolve([]));
    jest.spyOn(app.store, 'find').mockImplementation(find as any);

    const input = new RelationInput();
    input.attrs = { type: 'categories', multiple: false, display: 'name', stream: Stream(null) } as any;
    input.query = 'kni';

    const enter = { key: 'Enter', preventDefault: jest.fn() } as unknown as KeyboardEvent;
    const other = { key: 'a', preventDefault: jest.fn() } as unknown as KeyboardEvent;

    input.onsearchkeydown(other);
    input.onsearchkeydown(enter);
    await flush();

    expect(other.preventDefault).not.toHaveBeenCalled();
    expect(enter.preventDefault).toHaveBeenCalled();
    expect(find).toHaveBeenCalledWith('categories', { filter: { q: 'kni' }, page: { offset: 0, limit: 20 } });
  });

  test('a slow earlier search does not overwrite newer results', async () => {
    const first = { id: () => '1' } as any;
    const second = { id: () => '2' } as any;
    let resolveFirst: (page: { items: any[]; hasMore: boolean }) => void = () => {};

    const input = new RelationInput();
    input.attrs = { type: 'categories', multiple: false, display: 'name', stream: Stream(null) } as any;
    input.fetchPage = jest
      .fn<() => Promise<{ items: any[]; hasMore: boolean }>>()
      .mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)))
      .mockImplementationOnce(() => Promise.resolve({ items: [second], hasMore: false }));

    const slow = input.loadItems();
    await input.loadItems();
    resolveFirst({ items: [first], hasMore: true });
    await slow;

    expect(input.items).toEqual([second]);
    expect(input.isLoading).toBe(false);
  });

  test('a failed load is not marked loaded, so the next one fetches again', async () => {
    const record = { id: () => '1' } as any;

    const input = new RelationInput();
    input.attrs = { type: 'categories', multiple: false, display: 'name', stream: Stream(null) } as any;
    input.fetchPage = jest
      .fn<() => Promise<{ items: any[]; hasMore: boolean }>>()
      .mockImplementationOnce(() => Promise.reject(requestError()))
      .mockImplementationOnce(() => Promise.resolve({ items: [record], hasMore: false }));

    await input.loadItems();

    expect(input.loaded).toBe(false);
    expect(input.failed).toBe(true);
    expect(input.isLoading).toBe(false);

    await input.loadItems();

    expect(input.loaded).toBe(true);
    expect(input.failed).toBe(false);
    expect(input.items).toEqual([record]);
  });

  test('only retry() leaves the error of a failed "Load more" while it loads', async () => {
    const input = new RelationInput();
    input.attrs = { type: 'categories', multiple: true, stream: Stream([]) } as any;
    const fetchPage = jest.spyOn(input, 'fetchPage').mockResolvedValue({ items: [model('1')], hasMore: true });
    await input.loadItems();
    fetchPage.mockRejectedValue(requestError());
    await input.loadMore();

    const retried = input.retry();
    expect(input.failed).toBe(true);
    await retried;

    input.loadMore();
    expect(input.failed).toBe(false);
  });

  test('pages through results: the next link offers "load more", which appends the next page', async () => {
    const pages: Record<number, any> = {
      0: Object.assign([model('1'), model('2')], { payload: { links: { next: '…' } } }),
      2: Object.assign([model('2'), model('3')], { payload: { links: {} } }),
    };
    // Without a descriptor for the type, the picker pages.
    const find = jest.fn((type: string, params: any) =>
      type === 'resource-schemas' ? Promise.reject({ status: 404 }) : Promise.resolve(pages[params.page.offset])
    );
    jest.spyOn(app.store, 'find').mockImplementation(find as any);

    const out = mq(RelationInput, { type: 'categories', multiple: true, display: 'name', stream: Stream([]), pageSize: 2 });
    await flush();
    out.redraw();

    expect(find).toHaveBeenLastCalledWith('categories', { page: { offset: 0, limit: 2 } });
    expect(out.find('.ResourceRelationInput-item')).toHaveLength(2);
    expect(out).toHaveElement('.ResourceRelationInput-more');

    out.click('.ResourceRelationInput-more');
    await flush();
    out.redraw();

    expect(find).toHaveBeenLastCalledWith('categories', { page: { offset: 2, limit: 2 } });
    // Record 2 is on both pages.
    expect(out.find('.ResourceRelationInput-item')).toHaveLength(3);
    expect(out).not.toHaveElement('.ResourceRelationInput-more');
  });

  test('without fulltext search on the related type, there is no search box', async () => {
    jest.spyOn(app.store, 'find').mockImplementation(jest.fn(() => Promise.resolve(Object.assign([], { payload: { links: {} } }))) as any);

    const searchable = mq(RelationInput, { type: 'categories', multiple: false, display: 'name', stream: Stream(null) });
    const plain = mq(RelationInput, { type: 'groups', multiple: false, display: 'name', stream: Stream(null), search: false });

    expect(searchable).toHaveElement('input.ResourceRelationInput-search');
    expect(plain).not.toHaveElement('input.ResourceRelationInput-search');
    expect(plain).toHaveElement('select');
  });

  test("core's groups, registered as unsearchable at boot, have no search box unless the spec asks for one", () => {
    jest.spyOn(app.store, 'find').mockImplementation(jest.fn(() => Promise.resolve(Object.assign([], { payload: { links: {} } }))) as any);

    const groups = mq(RelationInput, { type: 'groups', multiple: true, display: 'nameSingular', stream: Stream([]) });
    const forced = mq(RelationInput, { type: 'groups', multiple: true, display: 'nameSingular', stream: Stream([]), search: true });

    expect(isSearchableType('groups')).toBe(false);
    expect(isSearchableType('categories')).toBe(true);
    expect(groups).not.toHaveElement('input.ResourceRelationInput-search');
    expect(forced).toHaveElement('input.ResourceRelationInput-search');
  });

  test('the loading row is not selectable', () => {
    const input = new RelationInput();
    input.attrs = { type: 'categories', multiple: false, display: 'name', stream: Stream(null) } as any;
    input.isLoading = true;

    expect(input.options().at(-1)).toMatchObject({ value: 'loading', disabled: true });
  });

  test('the single picker keeps the loaded order, integer-like ids included', async () => {
    jest
      .spyOn(app.store, 'find')
      .mockImplementation(jest.fn(() => Promise.resolve(Object.assign([model('12'), model('3'), model('7')], { payload: { links: {} } }))) as any);

    const out = mq(RelationInput, {
      type: 'categories',
      multiple: false,
      nullable: true,
      placeholder: 'None',
      display: 'name',
      stream: Stream(null),
    });
    out.trigger('select', 'focus', {} as Event);
    await flush();
    out.redraw();

    expect(out.find('option').map((o: any) => o.getAttribute('value'))).toEqual(['', '12', '3', '7']);
    expect(out.first('option').textContent).toBe('None');
    expectCoreSelectMarkup(out);
  });

  test('a pending search hides "Load more" until its first page lands', () => {
    jest.useFakeTimers();

    try {
      const input = new RelationInput();
      input.attrs = { type: 'categories', multiple: true, display: 'name', stream: Stream([]) } as any;
      input.hasMore = true;

      input.search('dri');

      expect(input.hasMore).toBe(false);
    } finally {
      jest.useRealTimers();
    }
  });

  describe('searching the single picker', () => {
    const page = (...ids: string[]) => Promise.resolve(Object.assign(ids.map(model), { payload: { links: {} } }));
    const values = (out: any) => out.find('option').map((option: any) => option.getAttribute('value'));
    let search: jest.Mock<() => Promise<any>>;

    beforeEach(() => {
      jest.useFakeTimers();
      search = jest.fn(() => page('3'));
      jest.spyOn(app.store, 'find').mockImplementation(((type: string, params: any) => {
        if (type === 'resource-schemas') return Promise.reject({ status: 404 });

        return params.filter ? search() : page('1', '2');
      }) as any);
    });

    afterEach(() => jest.useRealTimers());

    async function focusSelect(out: any) {
      out.trigger('select', 'focus', {} as Event);
      await jest.advanceTimersByTimeAsync(0);
      out.redraw();
    }

    async function loadedPicker() {
      const out = mq(RelationInput, { type: 'categories', multiple: false, display: 'name', stream: Stream(model('9')) });

      await focusSelect(out);
      expect(values(out)).toEqual(['9', '1', '2']);

      return out;
    }

    test('focusing the select after a failed search repeats the search and keeps the selection', async () => {
      search.mockImplementationOnce(() => Promise.reject(requestError()));
      const out = await loadedPicker();

      out.setValue('.ResourceRelationInput-search', 'x');
      await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
      await focusSelect(out);

      expect(values(out)).toEqual(['9', '3']);
      expect(out.first('select').value).toBe('9');
    });

    test('moving from the search box to the select sends the search once', async () => {
      const out = await loadedPicker();

      out.setValue('.ResourceRelationInput-search', 'x');
      await focusSelect(out);
      await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
      out.redraw();

      expect(search).toHaveBeenCalledTimes(1);
      expect(values(out)).toEqual(['9', '3']);
    });

    test('moving to the select after correcting a failed search sends the new search once', async () => {
      search.mockImplementationOnce(() => Promise.reject(requestError()));
      const out = await loadedPicker();

      out.setValue('.ResourceRelationInput-search', 'x');
      await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
      search.mockClear();

      out.setValue('.ResourceRelationInput-search', 'xy');
      await focusSelect(out);
      await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
      out.redraw();

      expect(search).toHaveBeenCalledTimes(1);
      expect(values(out)).toEqual(['9', '3']);
    });

    test.each([
      ['moving to the select', (out: any) => focusSelect(out)],
      ['pressing Enter', (out: any) => out.trigger('.ResourceRelationInput-search', 'keydown', { key: 'Enter' })],
    ])('%s right after typing the first search sends it once', async (_, act) => {
      const out = mq(RelationInput, { type: 'categories', multiple: false, display: 'name', stream: Stream(model('9')) });

      out.setValue('.ResourceRelationInput-search', 'x');
      await act(out);
      await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
      out.redraw();

      expect(search).toHaveBeenCalledTimes(1);
      expect(values(out)).toEqual(['9', '3']);
    });

    test.each([
      ['the first search', false],
      ['a search typed after a failed one', true],
    ])('moving to the select while %s is loading waits for its response', async (_, failedBefore) => {
      const out = mq(RelationInput, { type: 'categories', multiple: false, display: 'name', stream: Stream(model('9')) });

      if (failedBefore) {
        search.mockImplementationOnce(() => Promise.reject(requestError()));
        out.setValue('.ResourceRelationInput-search', 'x');
        await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
        search.mockClear();
      }

      let respond: (response: any) => void = () => {};
      search.mockImplementationOnce(() => new Promise((resolve) => (respond = resolve)));

      out.setValue('.ResourceRelationInput-search', 'xy');
      await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
      await focusSelect(out);
      respond(page('3'));
      await jest.advanceTimersByTimeAsync(0);
      out.redraw();

      expect(search).toHaveBeenCalledTimes(1);
      expect(values(out)).toEqual(['9', '3']);
    });

    test('returning to the select while its first options are loading requests them once', async () => {
      const out = mq(RelationInput, { type: 'categories', multiple: false, display: 'name', stream: Stream(model('9')) });

      out.trigger('select', 'focus', {} as Event);
      await focusSelect(out);

      expect(jest.mocked(app.store.find).mock.calls.filter(([type]) => type === 'categories')).toHaveLength(1);
      expect(values(out)).toEqual(['9', '1', '2']);
    });
  });

  describe('a load that fails', () => {
    const fail = () => Promise.reject(requestError());
    const page = (ids: string[], links = {}) => Promise.resolve(Object.assign(ids.map(model), { payload: { links } }));
    const labels = (out: any) => out.find('.ResourceRelationInput-item').map((item: any) => item.textContent);
    let respond: jest.Mock<(params: any) => Promise<any>>;

    beforeEach(() => {
      jest.useFakeTimers();
      respond = jest.fn(() => page(['1', '2']));
      jest
        .spyOn(app.store, 'find')
        .mockImplementation(((type: string, params: any) =>
          type === 'resource-schemas' ? Promise.reject({ status: 404 }) : respond(params)) as any);
    });

    afterEach(() => jest.useRealTimers());

    async function settle(out: any, delay = 0) {
      await jest.advanceTimersByTimeAsync(delay);
      out.redraw();
    }

    async function picker(attrs = {}) {
      const out = mq(RelationInput, { type: 'groups', multiple: true, display: 'name', stream: Stream([]), ...attrs });
      await settle(out);

      return out;
    }

    async function failedPicker(attrs = {}) {
      respond.mockImplementationOnce(fail);

      return picker(attrs);
    }

    test('is reported below the current selection of a multiple picker, with a retry button', async () => {
      const out = await failedPicker({ stream: Stream([model('9')]) });

      expect(out).not.toHaveElement('.ResourceRelationInput-search');
      expect(labels(out)).toEqual(['Item 9']);
      expect(out).toHaveElement('.ResourceRelationInput-list + .ResourceRelationInput-error');
      expect(out.first('.ResourceRelationInput-error[role=alert] span').textContent).toBe(
        app.translator.trans('core.lib.resource.relation.load_error', {}, true)
      );
      expect(out.first('.ResourceRelationInput-error button').textContent).toBe(
        app.translator.trans('core.lib.resource.relation.retry_button', {}, true)
      );
    });

    test('retrying requests the first page and shows its options in place of the error', async () => {
      const out = await failedPicker();
      respond.mockClear();

      out.click('.ResourceRelationInput-retry');

      expect(out).toHaveElement('.ResourceRelationInput-retry .LoadingIndicator');
      expect(out.find('.LoadingIndicator')).toHaveLength(1);

      await settle(out);

      expect(respond.mock.calls).toEqual([[{ page: { offset: 0, limit: 20 } }]]);
      expect(labels(out)).toEqual(['Item 1', 'Item 2']);
      expect(out).not.toHaveElement('.ResourceRelationInput-error');
    });

    test('the first load shows that it is loading below the current selection', async () => {
      const out = mq(RelationInput, { type: 'groups', multiple: true, display: 'name', stream: Stream([model('9')]) });

      expect(labels(out)).toEqual(['Item 9']);
      expect(out.find('.LoadingIndicator')).toHaveLength(1);

      await settle(out);

      expect(out).not.toHaveElement('.LoadingIndicator');
    });

    test('a retry that fails too can be repeated', async () => {
      const out = await failedPicker();
      respond.mockImplementationOnce(fail);

      out.click('.ResourceRelationInput-retry');
      await settle(out);

      expect(out).toHaveElement('.ResourceRelationInput-retry');
    });

    test('typing a search takes the error away before the search is sent', async () => {
      const out = await failedPicker({ search: true });
      expect(out).toHaveElement('.ResourceRelationInput-error');

      out.setValue('.ResourceRelationInput-search', 'x');

      expect(respond).toHaveBeenCalledTimes(1);
      expect(out).not.toHaveElement('.ResourceRelationInput-error');
    });

    test('retrying a failed search repeats the search', async () => {
      const out = await picker({ search: true });
      respond.mockImplementationOnce(fail);

      out.setValue('.ResourceRelationInput-search', 'x');
      await settle(out, RelationInput.SEARCH_DELAY);
      respond.mockImplementationOnce(() => page(['3']));
      out.click('.ResourceRelationInput-retry');
      await settle(out);

      expect(respond).toHaveBeenLastCalledWith({ filter: { q: 'x' }, page: { offset: 0, limit: 20 } });
      expect(labels(out)).toEqual(['Item 3']);
    });

    test('a disabled picker cannot retry', async () => {
      const out = await failedPicker({ disabled: true });

      expect(out.first('.ResourceRelationInput-retry').disabled).toBe(true);
    });

    test('retrying a failed "Load more" requests the next page and keeps the options already loaded', async () => {
      respond.mockImplementationOnce(() => page(['1', '2'], { next: '…' })).mockImplementationOnce(fail);
      const out = await picker();

      out.click('.ResourceRelationInput-more');
      await settle(out);

      expect(out).toHaveElement('.ResourceRelationInput-error');
      expect(out).not.toHaveElement('.ResourceRelationInput-more');

      respond.mockImplementationOnce(() => page(['3']));
      out.click('.ResourceRelationInput-retry');

      expect(labels(out)).toEqual(['Item 1', 'Item 2']);

      await settle(out);

      expect(respond).toHaveBeenLastCalledWith({ page: { offset: 2, limit: 20 } });
      expect(labels(out)).toEqual(['Item 1', 'Item 2', 'Item 3']);
    });

    test('is reported below the select of a single picker', async () => {
      const out = await picker({ multiple: false, stream: Stream(null) });
      respond.mockImplementationOnce(fail);

      out.trigger('select', 'focus', {} as Event);
      await settle(out);

      expect(out).toHaveElement('.Select + .ResourceRelationInput-error');
    });

    test.each([
      [
        'throws',
        (error: Error) => {
          throw error;
        },
      ],
      ['rejects', (error: Error) => Promise.reject(error)],
    ])('an overridden fetchPage() that %s has its error printed, and the picker can retry', async (_, breaks) => {
      const logged = jest.spyOn(console, 'error').mockImplementation(() => {});
      const error = new TypeError('broken override');
      jest.spyOn(RelationInput.prototype, 'fetchPage').mockImplementationOnce(() => breaks(error));
      const out = await picker();

      expect(out).toHaveElement('.ResourceRelationInput-error');
      expect(logged.mock.calls.flat()).toContain(error);

      out.click('.ResourceRelationInput-retry');
      await settle(out);

      expect(labels(out)).toEqual(['Item 1', 'Item 2']);
      expect(out).not.toHaveElement('.ResourceRelationInput-error');
    });

    test('a failed request, which has shown its own alert, is not printed', async () => {
      const logged = jest.spyOn(console, 'error').mockImplementation(() => {});
      const out = await failedPicker();

      expect(out).toHaveElement('.ResourceRelationInput-error');
      expect(logged).not.toHaveBeenCalled();
    });
  });

  describe('the keyboard focus', () => {
    type Response = { ids: string[]; next?: boolean } | 'fails';
    let root: HTMLElement;
    let respond: (response: Response) => Promise<void>;

    // Nothing here calls `m.redraw()`: the redraw the picker asks for runs in the next frame.
    const nextFrame = () => new Promise((resolve) => setTimeout(resolve, 50));

    beforeEach(() => {
      let answer: (response: Response) => void;

      jest.spyOn(app.store, 'find').mockImplementation(((type: string) => {
        if (type === 'resource-schemas') return Promise.reject({ status: 404 });

        return new Promise((resolve, reject) => {
          answer = (response) =>
            response === 'fails'
              ? reject(requestError())
              : resolve(Object.assign(response.ids.map(model), { payload: { links: response.next ? { next: '…' } : {} } }));
        });
      }) as any);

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

    const find = (name: string) => root.querySelector<HTMLButtonElement>(`.ResourceRelationInput-${name}`)!;
    const focused = () => document.activeElement!.closest('.ResourceRelationInput-item')?.textContent;

    async function mounted(response: Response, attrs = {}) {
      m.mount(root, {
        view: () => m(RelationInput as any, { type: 'groups', multiple: true, display: 'name', stream: Stream([model('9')]), ...attrs }),
      });
      root.querySelector('select')?.focus();
      await flush();
      await respond(response);
    }

    async function press(name: string) {
      const button = find(name);
      button.focus();
      button.click();
      await nextFrame();

      expect(document.activeElement).toBe(button);

      return button;
    }

    test.each([
      ['the last page', false],
      ['a page with more to follow', true],
    ])('"Retry" that brings %s: on the first option it brought', async (_, next) => {
      await mounted('fails');

      await press('retry');
      await respond({ ids: ['1', '2'], next });

      expect(focused()).toBe('Item 1');
    });

    test('"Retry" that fails again: still on the button', async () => {
      await mounted('fails');

      const button = await press('retry');
      await respond('fails');

      expect(document.activeElement).toBe(button);
      expect(button.isConnected).toBe(true);
    });

    test('"Load more" that brings the last page: on the first option it brought', async () => {
      await mounted({ ids: ['1', '2'], next: true });

      await press('more');
      await respond({ ids: ['2', '3', '4'] });

      expect(focused()).toBe('Item 3');
    });

    test('"Load more" that brings a middle page: still on the button', async () => {
      await mounted({ ids: ['1', '2'], next: true });

      const button = await press('more');
      await respond({ ids: ['3'], next: true });

      expect(document.activeElement).toBe(button);
    });

    test('"Load more" that fails: on "Retry", then on the first option the retry brought', async () => {
      await mounted({ ids: ['1', '2'], next: true });

      await press('more');
      await respond('fails');

      expect(document.activeElement).toBe(find('retry'));

      await press('retry');
      await respond({ ids: ['3', '4'], next: true });

      expect(focused()).toBe('Item 3');
    });

    test('"Retry" of a single picker: on the select', async () => {
      await mounted('fails', { multiple: false, stream: Stream(null) });

      await press('retry');
      await respond({ ids: ['1', '2'], next: true });

      expect(find('error')).toBeNull();
      expect(document.activeElement).toBe(root.querySelector('select'));
    });

    test('back on the select after a failed load: loads again without a "Retry" that ignores a press', async () => {
      await mounted('fails', { multiple: false, stream: Stream(null) });
      const select = root.querySelector('select')!;

      select.blur();
      select.focus();
      await nextFrame();

      expect(Array.from(select.options, (option) => option.value)).toContain('loading');
      expect(root.querySelector('button')).toBeNull();

      await respond('fails');

      expect(find('retry')).not.toBeNull();
    });

    test('"Load more" of a single picker that brings the last page: on the select', async () => {
      await mounted({ ids: ['1', '2'], next: true }, { multiple: false, stream: Stream(null), search: true });

      await press('more');
      await respond({ ids: ['3'] });

      expect(document.activeElement).toBe(root.querySelector('select'));
    });

    test('a load that brings nothing new: on the last option', async () => {
      await mounted({ ids: ['1', '2'], next: true });

      await press('more');
      await respond({ ids: ['2'] });

      expect(focused()).toBe('Item 2');
    });

    test('a load that leaves no option: on the search box', async () => {
      await mounted('fails', { stream: Stream([]), search: true });

      await press('retry');
      await respond({ ids: [] });

      expect(document.activeElement).toBe(find('search'));
    });

    test('moved on while it loads: left alone', async () => {
      await mounted('fails');

      await press('retry');
      const selected = root.querySelector<HTMLInputElement>('.ResourceRelationInput-item input')!;
      selected.focus();
      await respond({ ids: ['1', '2'] });

      expect(focused()).toBe('Item 9');
    });
  });

  describe('a typed search, until its response arrives', () => {
    let root: HTMLElement;
    let respond: () => void;

    const wait = (delay: number) => new Promise((resolve) => setTimeout(resolve, delay));
    // Nothing here calls `m.redraw()`: the redraw the picker asks for runs in the next frame.
    const nextFrame = () => wait(50);

    beforeEach(() => {
      const page = (...ids: string[]) => Object.assign(ids.map(model), { payload: { links: {} } });

      jest.spyOn(app.store, 'find').mockImplementation(((type: string, params: any) => {
        if (type === 'resource-schemas') return Promise.reject({ status: 404 });
        if (!params.filter) return Promise.resolve(page('1', '2'));

        return new Promise((resolve) => (respond = () => resolve(page('3'))));
      }) as any);

      root = document.body.appendChild(document.createElement('div'));
    });

    afterEach(() => {
      m.mount(root, null);
      root.remove();
    });

    async function searching(attrs: Record<string, unknown>) {
      m.mount(root, { view: () => m(RelationInput as any, { type: 'groups', display: 'name', search: true, ...attrs }) });
      root.querySelector('select')?.focus();
      await nextFrame();

      const search = root.querySelector<HTMLInputElement>('.ResourceRelationInput-search')!;
      search.value = 'x';
      search.dispatchEvent(new Event('input'));
      await wait(RelationInput.SEARCH_DELAY);
      await nextFrame();
    }

    test('a multiple picker shows that it is loading below the options still listed', async () => {
      const labels = () => Array.from(root.querySelectorAll('.ResourceRelationInput-item'), (item) => item.textContent);
      await searching({ multiple: true, stream: Stream([]) });

      expect(labels()).toEqual(['Item 1', 'Item 2']);
      expect(root.querySelector('.ResourceRelationInput-list + [role=status]')).not.toBeNull();

      respond();
      await nextFrame();

      expect(labels()).toEqual(['Item 3']);
      expect(root.querySelector('[role=status]')).toBeNull();
    });

    test('a single picker shows that it is loading as its last option', async () => {
      const values = () => Array.from(root.querySelectorAll('option'), (option) => option.value);
      await searching({ multiple: false, stream: Stream(null) });

      expect(values()).toEqual(['', '1', '2', 'loading']);

      respond();
      await nextFrame();

      expect(values()).toEqual(['', '3']);
    });
  });

  test('a response still in flight when search() starts its debounce is dropped', async () => {
    jest.useFakeTimers();

    try {
      let resolveOld: (page: { items: any[]; hasMore: boolean }) => void = () => {};
      let resolveNew: (page: { items: any[]; hasMore: boolean }) => void = () => {};

      const input = new RelationInput();
      input.attrs = { type: 'categories', multiple: true, display: 'name', stream: Stream([]) } as any;
      input.fetchPage = jest
        .fn<() => Promise<{ items: any[]; hasMore: boolean }>>()
        .mockImplementationOnce(() => new Promise((resolve) => (resolveOld = resolve)))
        .mockImplementationOnce(() => new Promise((resolve) => (resolveNew = resolve)));

      const initial = input.loadItems();
      input.search('dri');

      // The old response lands during the debounce.
      resolveOld({ items: [{ id: () => 'old' }], hasMore: true });
      await initial;

      expect(input.items).toEqual([]);
      expect(input.hasMore).toBe(false);
      expect(input.isLoading).toBe(false);

      jest.advanceTimersByTime(RelationInput.SEARCH_DELAY);
      resolveNew({ items: [{ id: () => 'new' }], hasMore: false });
      await Promise.resolve();
      await Promise.resolve();
      await Promise.resolve();

      expect(input.items.map((item) => item.id())).toEqual(['new']);
      expect(input.loaded).toBe(true);
    } finally {
      jest.useRealTimers();
    }
  });
});

describe('filter and field resolvers', () => {
  beforeAll(() => bootAdmin());

  const filterInput = (filter: Parameters<typeof resolveFilterInput>[0], d: FieldDescriptor | null = null) =>
    resolveFilterInput(filter, d, defaultFilterResolvers()) as InputSpec;

  test('enum choices are labelled by enumLabels, raw values otherwise', () => {
    const field = fd('status', 'string', { constraints: { enum: ['draft', 'live', 'toString'] }, enumLabels: { draft: 'Draft' } });

    expect((resolveInput(field, defaultInputResolvers()).input as InputSpec).choices).toEqual([
      ['draft', 'Draft'],
      ['live', 'live'],
      ['toString', 'toString'],
    ]);
    expect(filterInput({ key: 'status', kind: 'enum', enum: ['draft', 'live'], enumLabels: { live: 'Live' } }, field).choices).toEqual([
      ['draft', 'draft'],
      ['live', 'Live'],
    ]);
    expect(filterInput({ key: 'status', kind: 'enum', enum: ['draft', 'live'] }, field).choices).toEqual([
      ['draft', 'Draft'],
      ['live', 'live'],
    ]);
  });

  test('a multiple enum or relationship filter is marked multiple', () => {
    expect(filterInput({ key: 'status', kind: 'enum', enum: ['a'], multiple: true })).toMatchObject({ type: 'enum', multiple: true });
    expect(filterInput({ key: 'group', kind: 'relationship', related: 'groups', multiple: true })).toEqual({
      type: 'relation',
      related: 'groups',
      multiple: true,
    });
  });

  test('date and number filters get their input, a range filter the range input', () => {
    expect(filterInput({ key: 'joined', kind: 'date' })).toEqual({ type: 'date' });
    expect(filterInput({ key: 'posts', kind: 'number' })).toEqual({ type: 'number' });
    expect(filterInput({ key: 'joined', kind: 'date', range: true })).toEqual({ type: 'range', kind: 'date' });
    expect(filterInput({ key: 'posts', kind: 'number', range: true })).toEqual({ type: 'range', kind: 'number', debounce: true });
  });

  test('relation inputs leave display unset without ui.display', () => {
    const plain = fd('category', 'toOne', { relationship: { types: ['categories'] } });
    const named = fd('category', 'toOne', { relationship: { types: ['categories'] }, ui: { display: 'title' } });

    expect(resolveInput(plain, defaultInputResolvers()).input).not.toHaveProperty('display');
    expect(resolveInput(named, defaultInputResolvers()).input).toMatchObject({ display: 'title' });
  });

  test('ui.hidden starts a column hidden, unless the resolver dropped it', () => {
    expect(resolveInput(fd('secret', 'string', { ui: { hidden: true } }), defaultInputResolvers()).column).toEqual({ hidden: true });
    expect(resolveInput(fd('secret', 'string'), defaultInputResolvers()).column).toBeUndefined();

    const resolvers = new ItemList<InputResolver>().add('none', () => ({ column: false }));
    expect(resolveInput(fd('secret', 'string', { ui: { hidden: true } }), resolvers).column).toBe(false);
  });

  test('a related record reads as its display attribute, else a common name, else its id', () => {
    app.store.models.labelled = Thing;
    let id = 0;
    const record = (attributes: Record<string, unknown>) => app.store.pushObject({ type: 'labelled', id: String(++id), attributes } as any)!;

    expect(relatedRecordLabel(record({ code: 'X1', name: 'Named' }), 'code')).toBe('X1');
    expect(relatedRecordLabel(record({ code: '', title: 'Titled' }), 'code')).toBe('Titled');
    expect(relatedRecordLabel(record({ title: '', username: 'jo' }))).toBe('jo');
    expect(relatedRecordLabel(record({ title: '', username: '' }))).toBe('4');
  });

  test('range values parse and format as from..to, either end empty', () => {
    expect(parseRange('2024-01-01..2024-12-31')).toEqual(['2024-01-01', '2024-12-31']);
    expect(parseRange('..10')).toEqual(['', '10']);
    expect(parseRange('5')).toEqual(['5', '5']);
    expect(parseRange('')).toEqual(['', '']);
    expect(formatRange('2024-01-01', '')).toBe('2024-01-01..');
    expect(formatRange('', '')).toBe('');
    expect(rangeLabel('2024-01-01..')).toContain('2024-01-01');
  });

  test('the range input writes from..to to the stream', async () => {
    const stream = Stream('');
    const inputs = (await loadedThings()).filterInputs();
    const out = mq({ view: () => inputs.render({ type: 'range', kind: 'date' }, { name: 'joined', label: 'Joined', stream }) });

    expect(out).toHaveElement('input[name="joined[from]"][type=date]');
    out.setValue('input[name="joined[from]"]', '2024-01-01');
    expect(stream()).toBe('2024-01-01..');

    out.redraw();
    out.setValue('input[name="joined[to]"]', '2024-02-01');
    expect(stream()).toBe('2024-01-01..2024-02-01');

    const numbers = Stream('..10');
    const range = mq({ view: () => inputs.render({ type: 'range', kind: 'number' }, { name: 'posts', stream: numbers }) });

    expect(range).toHaveElementAttr('input[name="posts[to]"]', 'value', '10');
    range.setValue('input[name="posts[to]"]', '');
    expect(numbers()).toBe('');
  });
});
