import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import CsvExport from '../../../../src/admin/components/resource/CsvExport';
import ResourceTable, { type ColumnData } from '../../../../src/admin/components/resource/ResourceTable';
import ResourceFormModal from '../../../../src/admin/components/resource/ResourceFormModal';
import BulkResultModal from '../../../../src/admin/components/resource/BulkResultModal';
import ResourceActionModal from '../../../../src/admin/components/resource/ResourceActionModal';
import ResourceDeleteModal from '../../../../src/admin/components/resource/ResourceDeleteModal';
import RequestError from '../../../../src/common/utils/RequestError';
import Model from '../../../../src/common/Model';
import ItemList from '../../../../src/common/utils/ItemList';
import type { ResourceAction } from '../../../../src/common/resource/actions';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ColumnPreferences from '../../../../src/common/resource/ColumnPreferences';
import ViewPreferences from '../../../../src/common/resource/ViewPreferences';
import type { BulkRunner } from '../../../../src/common/resource/BulkRunner';
import {
  bootAdmin,
  descriptor,
  fd,
  flush,
  modalAttrs,
  modalClass,
  occurrences,
  render,
  schemaDocument,
} from '../../../unit/common/resource/fixtures';

class Thing extends Model {}

const things = descriptor([fd('name', 'string', { sortable: true }), fd('price', 'number', { sortable: true })], {
  sorts: ['name', 'price'],
  filters: [{ key: 'status', kind: 'enum', enum: ['draft', 'live'] }],
  rowAbilities: { edit: 'canEdit', delete: 'canDelete' },
});

const text = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`core.${key}`, params, true);

function thing(id: string, attributes: Record<string, unknown> = {}): Thing {
  return app.store.pushObject<Thing>({ type: 'things', id, attributes: { name: `Thing ${id}`, ...attributes } } as any)!;
}

function results(models: Model[], total?: number, links: Record<string, unknown> = {}) {
  return Object.assign([...models], { payload: { data: [], meta: { page: { total } }, links } });
}

function definitionWith(change: (items: ItemList<ResourceAction<Thing>>) => void): ResourceDefinition<Thing> {
  const definition = new ResourceDefinition<Thing>('things');

  definition.resourceActions = () => {
    const items: ItemList<ResourceAction<any>> = ResourceDefinition.prototype.resourceActions.call(definition);
    change(items);

    return items;
  };

  return definition;
}

const withAction = (action: ResourceAction<Thing>) => definitionWith((items) => items.add(action.key, action));

function check(out: any, selector: string, checked: boolean) {
  out.first(selector).checked = checked;
  out.trigger(selector, 'change');
}

const columnToggle = (key: string) => `.ResourceTable-columnToggle input[name="${key}"]`;
const columnToggles = (out: any) => out.find('.ResourceTable-columnToggle input').map((input: Element) => input.getAttribute('name'));
const shownColumns = (out: any) => out.find('th[data-column-name]').map((header: Element) => header.getAttribute('data-column-name'));

describe('ResourceTable', () => {
  let find: jest.Mock<any>;

  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  beforeEach(async () => {
    clearDescriptorCache();
    window.history.replaceState(null, '', '/admin#/things');
    app.request = jest.fn(() => Promise.resolve(schemaDocument(things))) as any;
    // Load the descriptor through the real store before list requests are stubbed.
    await new ResourceDefinition('things').load();
    find = jest.fn(() => Promise.resolve(results([thing('1', { canEdit: true, canDelete: true }), thing('2')])));
    jest.spyOn(app.store, 'find').mockImplementation(find as any);
    app.modal.show = jest.fn() as any;
    ColumnPreferences.clear();
    ViewPreferences.clear();
    window.localStorage.clear();
  });

  afterEach(() => {
    jest.useRealTimers();
    jest.restoreAllMocks();
  });

  const lastParams = () => (find.mock.calls.at(-1) as any)[1];

  async function rendered(attrs: Record<string, unknown> = {}, component: typeof ResourceTable = ResourceTable) {
    const { out, modal: table } = await render<ResourceTable<Thing>>(component, { definition: new ResourceDefinition<Thing>('things'), ...attrs });

    return { out, table };
  }

  async function settle(out: any) {
    await flush();
    await flush();
    out.redraw();
  }

  async function shownModal(): Promise<{ modal: any; attrs: any }> {
    const [modal, attrs] = (app.modal.show as jest.Mock<any>).mock.calls.at(-1) as [unknown, any];

    return { modal: await modalClass(modal), attrs };
  }

  test('a header click sorts ascending, then descending, then by the default', async () => {
    const { out } = await rendered();
    const sorts = [];

    for (let i = 0; i < 3; i++) {
      out.click('th[data-column-name=price] button');
      await settle(out);
      sorts.push([lastParams().sort, out.first('th[data-column-name=price]').getAttribute('aria-sort')]);
    }

    expect(sorts).toEqual([
      ['price', 'ascending'],
      ['-price', 'descending'],
      [undefined, 'none'],
    ]);
  });

  test('a typed search is sent once, when typing pauses', async () => {
    const { out } = await rendered();
    find.mockClear();
    jest.useFakeTimers();

    out.setValue('input.ResourceTable-search', 'kni');
    out.setValue('input.ResourceTable-search', 'knife');
    await jest.runAllTimersAsync();

    expect(find).toHaveBeenCalledTimes(1);
    expect(lastParams().filter).toEqual({ q: 'knife' });
  });

  test('removing the table drops the pending search and aborts a running export', async () => {
    const { out, table } = await rendered();
    find.mockImplementation(() => new Promise(() => {}));
    table.exportCsv();
    await flush();
    const { signal } = table.csv.running!.controller;
    find.mockClear();
    jest.useFakeTimers();

    out.setValue('input.ResourceTable-search', 'knife');
    table.onremove({} as any);
    await jest.runAllTimersAsync();

    expect(find).not.toHaveBeenCalled();
    expect(signal.aborted).toBe(true);
  });

  test('create, edit and delete open their modals', async () => {
    const definition = new ResourceDefinition<Thing>('things');
    const { out } = await rendered({ definition });
    const model = app.store.getById('things', '1');

    out.click('.ResourceTable-create');
    expect(await shownModal()).toEqual({ modal: ResourceFormModal, attrs: expect.objectContaining({ definition, model: null }) });

    out.click('tr[data-id="1"] .ResourceTable-edit');
    expect(await shownModal()).toEqual({ modal: ResourceFormModal, attrs: expect.objectContaining({ definition, model }) });

    out.click('tr[data-id="1"] .ResourceTable-delete');
    expect(await shownModal()).toEqual({ modal: ResourceDeleteModal, attrs: expect.objectContaining({ definition, model }) });
  });

  test('rows stay on screen while others load', async () => {
    let respond!: (value: unknown) => void;
    find.mockImplementation(() => new Promise((resolve) => (respond = resolve)));

    const { out } = await rendered();

    expect(out).toHaveElement('.ResourceTable-container--loading');
    expect(out).not.toHaveElement('.ResourceTable-empty');

    respond(results([thing('1')]));
    await settle(out);
    out.click('th[data-column-name=price] button');
    out.redraw();

    expect(out).toHaveElement('.ResourceTable-container--loading');
    expect(out).toHaveElement('tr[data-id="1"]');

    respond(results([thing('3')]));
    await settle(out);

    expect(out).not.toHaveElement('.ResourceTable-container--loading');
    expect(out).toHaveElement('tr[data-id="3"]');
    expect(out).not.toHaveElement('tr[data-id="1"]');
  });

  describe('when a request fails', () => {
    beforeEach(() => {
      jest.spyOn(console, 'error').mockImplementation(() => {});
    });

    const failed = (status: number) => Promise.reject(new RequestError(status, '', { url: '/api/things' } as any, {} as any));

    test('a saved filter that the server rejects can still be cleared', async () => {
      const answer = find.getMockImplementation()!;
      find.mockImplementation((...args: any[]) => ((args[1] as any).filter?.status ? failed(422) : answer(...args)));
      ViewPreferences.save('things', { filter: { status: 'live' } });

      const { out } = await rendered();

      expect(out).not.toHaveElement('.LoadingIndicator');
      expect(out).not.toHaveElement('.ResourceTable-empty');

      out.click('.ResourceTable-clearFilters');
      await settle(out);

      expect(out.find('tr[data-id]')).toHaveLength(2);
    });

    test.each([
      ['a refused descriptor names the missing permission', 403, 'permission_denied'],
      ['a descriptor that fails to load does not speak of permissions', 500, 'load_error'],
    ])('%s, in place of the table', async (_, status, message) => {
      clearDescriptorCache();
      find.mockImplementation(() => failed(status));

      const { out } = await rendered();

      expect(out.first('.ResourceTable-error').textContent).toBe(text(`admin.resource.table.${message}`));
      expect(out).not.toHaveElement('.ResourceTable-toolbar');
    });

    test('an error in the code of the definition shows the error box, not an endless loading indicator', async () => {
      const definition = new ResourceDefinition<Thing>('things');
      definition.query = () => {
        throw new Error('broken');
      };

      const { out } = await rendered({ definition });

      expect(out.first('.ResourceTable-error').textContent).toBe(text('admin.resource.table.load_error'));
    });
  });

  test('columns show by the choice of the user, else by their default', async () => {
    const columns = new ItemList<ColumnData<Thing>>()
      .add('label', { name: 'Label', content: (model) => `#${model.id()}`, toggleable: false }, 30)
      .add('name', { name: 'Name', content: () => null }, 20)
      .add('price', { name: 'Price', content: () => null, hidden: true }, 10);
    const choices: [string, boolean][] = [
      ['gone', false],
      ['label', false],
      ['name', false],
    ];
    ColumnPreferences.save('things', new Map(choices));

    const { out } = await rendered({ columns });

    expect(shownColumns(out)).toEqual(['label']);
    expect(out.first('td[data-column-name=label]').textContent).toBe('#1');
    expect(columnToggles(out)).toEqual(['name', 'price']);

    check(out, columnToggle('price'), true);

    expect(shownColumns(out)).toEqual(['label', 'price']);
    expect(ColumnPreferences.load('things')).toEqual(new Map([...choices, ['price', true]]));
  });

  test('rowAttrs() and containerClassName() add to the row and the container', async () => {
    class MarkedTable extends ResourceTable<any> {
      rowAttrs = (model: Model) => ({ 'data-thing': model.id(), className: 'Thing-row' });
      containerClassName = () => 'Things-grid';
    }

    const { out } = await rendered({}, MarkedTable as any);

    expect(out).toHaveElement('.ResourceTable-container.Things-grid tr.ResourceTable-row.Thing-row[data-thing="1"]');
  });

  describe('CSV export', () => {
    test('is offered if canExport(), and exports the columns that are shown', async () => {
      const start = jest.spyOn(CsvExport.prototype, 'start').mockResolvedValue();
      const definition = new ResourceDefinition<Thing>('things');
      const { out } = await rendered({ definition });

      check(out, columnToggle('price'), false);
      out.click('.ResourceTable-export');

      expect(start.mock.calls[0][0].map(([key]) => key)).toEqual(['name', 'actions']);

      definition.canExport = () => false;
      out.redraw();

      expect(out).not.toHaveElement('.ResourceTable-export');
    });

    test('can be cancelled from the toolbar while it runs', async () => {
      const { out, table } = await rendered();
      find.mockImplementation(() => new Promise(() => {}));
      table.exportCsv();
      out.redraw();
      const { signal } = table.csv.running!.controller;

      expect(out).toHaveElement('.ResourceTable-export[disabled]');

      out.click('.ResourceTable-exportProgress');

      expect(signal.aborted).toBe(true);
    });

    test('alerts a failure and can be started again', async () => {
      const { out, table } = await rendered();
      const alert = jest.spyOn(app.alerts, 'show').mockImplementation(() => 0 as any);
      jest.spyOn(console, 'error').mockImplementation(() => {});
      find.mockImplementation(() => Promise.reject(new Error('500')));

      await table.exportCsv();
      out.redraw();

      expect(alert).toHaveBeenCalledWith({ type: 'error' }, app.translator.trans('core.admin.resource.table.export_error'));
      expect(out).not.toHaveElement('.ResourceTable-exportProgress');
      expect(out).not.toHaveElement('.ResourceTable-export[disabled]');
    });
  });

  test('a row has the actions its record allows, edit first and delete last', async () => {
    const { out } = await rendered({
      definition: withAction({ key: 'ping', label: 'Ping', scope: 'row', applies: (model) => model.id() === '1', run: async () => {} }),
    });

    expect(out.find('tr[data-id="1"] .ResourceTable-rowMenu .Dropdown-menu > li').map((item: Element) => item.className)).toEqual([
      'item-edit',
      'item-ping',
      'Dropdown-separator',
      'item-delete',
    ]);
    expect(out).not.toHaveElement('tr[data-id="2"] .ResourceTable-rowMenu');
    expect(shownColumns(out)).toEqual(['name', 'price', 'actions']);
    expect(columnToggles(out)).toEqual(['name', 'price']);
    expect(out).not.toHaveElement('.ResourceTable-selectAll');
  });

  test('a running row action shows on its row only', async () => {
    let finish!: () => void;
    const run = () => new Promise<void>((resolve) => (finish = resolve));
    const { out } = await rendered({ definition: withAction({ key: 'ping', label: 'Ping', run }) });

    out.click('tr[data-id="1"] .ResourceTable-ping');
    out.redraw();

    expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-ping.loading');
    expect(out).not.toHaveElement('tr[data-id="2"] .ResourceTable-ping.loading');

    finish();
    await settle(out);

    expect(out).not.toHaveElement('.ResourceTable-ping.loading');
  });

  describe('selecting rows', () => {
    test('shows their number and the bulk actions in place of the toolbar, until "Cancel"', async () => {
      const { out } = await rendered({ definition: withAction({ key: 'archive', label: 'Archive', scope: 'bulk', run: async () => {} }) });

      check(out, '.ResourceTable-selectAll', true);

      expect(out).toHaveElement('.ResourceTable-batchBar .ResourceTable-bulkArchive');
      expect(out).not.toHaveElement('.ResourceTable-toolbarView');
      expect(out.first('.ResourceTable-status').textContent).toBe(text('admin.resource.table.selected', { count: 2 }));

      check(out, 'tr[data-id="2"] input.ResourceTable-select', false);

      expect(out.first('.ResourceTable-batchCount').textContent).toBe(text('admin.resource.table.selected', { count: 1 }));
      expect(out).not.toHaveElement('.ResourceTable-selectAll:checked');

      check(out, '.ResourceTable-selectAll', false);

      expect(out).toHaveElement('.ResourceTable-toolbarView');

      check(out, '.ResourceTable-selectAll', true);
      out.click('.ResourceTable-batchCancel');

      expect(out).toHaveElement('.ResourceTable-toolbarView');
      expect(out).not.toHaveElement('input.ResourceTable-select:checked');
    });

    test('a bulk delete deletes the rows that allow it, after a confirmation, and reloads the list', async () => {
      find.mockImplementation(() => Promise.resolve(results([thing('1', { canDelete: true }), thing('2'), thing('3', { canDelete: true })])));
      const { out } = await rendered({
        definition: definitionWith((items) => items.setContent('delete', { ...items.get('delete'), scope: 'both' })),
      });
      const request = jest.fn((_options: any) => Promise.resolve());
      app.request = request as any;
      find.mockClear();

      check(out, '.ResourceTable-selectAll', true);

      expect(out).toHaveElement('.ResourceTable-selectAll:checked');
      expect(out).toHaveElement('tr[data-id="2"] input.ResourceTable-select[disabled]:not(:checked)');

      out.click('.ResourceTable-batchBar .ResourceTable-bulkDelete');
      const { modal, attrs } = await shownModal();

      expect(modal).toBe(ResourceActionModal);
      expect(attrs.models.map((model: Thing) => model.id())).toEqual(['1', '3']);
      expect(request).not.toHaveBeenCalled();

      const dialog = mq(ResourceActionModal, modalAttrs(attrs));
      expect(dialog).toContainRaw(text('lib.resource.bulk.delete_confirmation_title', { count: 2 }));
      dialog.trigger('form', 'submit', {} as Event);
      await settle(dialog);

      expect(request.mock.calls.map(([{ method, url }]) => `${method} ${url}`)).toEqual([
        'DELETE https://example.test/api/things/1',
        'DELETE https://example.test/api/things/3',
      ]);
      expect((await shownModal()).modal).toBe(BulkResultModal);
      expect(find).toHaveBeenCalledTimes(1);
    });

    test("an action that needs no confirmation runs at once, with the table's bulkRunner()", async () => {
      const run = jest.fn((models: any[]) => Promise.resolve({ ok: models, failed: [] }));

      class RunnerTable extends ResourceTable<any> {
        bulkRunner(): BulkRunner {
          return { run };
        }
      }

      const definition = withAction({ key: 'touch', label: 'Touch', scope: 'bulk', run: async () => {} });
      const { out } = await rendered({ definition }, RunnerTable as any);

      check(out, 'tr[data-id="1"] input.ResourceTable-select', true);
      out.click('.ResourceTable-bulkTouch');
      await settle(out);

      expect(run.mock.calls[0][0]).toEqual([app.store.getById('things', '1')]);
      expect((await shownModal()).modal).toBe(BulkResultModal);
    });

    test("an action's fields are filled in the confirmation and passed to run()", async () => {
      const run = jest.fn(() => Promise.resolve());
      const ondone = jest.fn();
      let color!: (value: unknown) => void;
      const fields = () =>
        new ItemList<any>()
          .add('note', { label: 'Note', input: { type: 'text' }, value: () => 'none' })
          .add('color', { label: 'Colour', input: (context: any) => ((color = context.stream), m('input')) });
      const { out } = await rendered({ definition: withAction({ key: 'tag', label: 'Tag', fields, run }) });

      check(out, 'tr[data-id="1"] input.ResourceTable-select', true);
      out.click('.ResourceTable-bulkTag');
      const dialog = mq(ResourceActionModal, modalAttrs({ ...(await shownModal()).attrs, ondone }));

      expect(dialog).toHaveElement('.ResourceActionModal-field--note input');
      color('red');
      dialog.trigger('form', 'submit', {} as Event);
      await settle(dialog);

      expect(run).toHaveBeenCalledWith(app.store.getById('things', '1'), { note: 'none', color: 'red' });
      expect(ondone).toHaveBeenCalledWith((await shownModal()).attrs.summary);
    });
  });

  test('a list with a total has a pagination, and refreshing keeps the page', async () => {
    find.mockImplementation(() => Promise.resolve(results([thing('1')], 45)));
    const { out } = await rendered();

    out.click('.ResourceTable-pagination .Pagination-next');
    await settle(out);

    expect(lastParams().page).toEqual({ offset: 20, limit: 20 });
    expect(out).toHaveElementAttr('.Pagination-input', 'value', '2');

    find.mockClear();
    out.click('.ResourceTable-refresh');

    expect(lastParams().page).toEqual({ offset: 20, limit: 20 });
  });

  test('a list without a total has "Previous" and "Next"', async () => {
    find.mockImplementation(() => Promise.resolve(results([thing('1')], undefined, { next: '…' })));
    const { out } = await rendered();

    expect(out).toHaveElement('.ResourceTable-prev[disabled]');

    out.click('.ResourceTable-next');
    await settle(out);

    expect(lastParams().page).toEqual({ offset: 20, limit: 20 });

    out.click('.ResourceTable-prev');

    expect(lastParams().page).toEqual({ offset: 0, limit: 20 });
  });

  test('an empty list offers to create a record, an empty search result to clear the search and filters', async () => {
    find.mockImplementation(() => Promise.resolve(results([], 0)));
    const { out: empty } = await rendered();

    expect(empty).toHaveElement('.ResourceTable-emptyCreate');
    expect(empty).not.toHaveElement('.ResourceTable-emptyClear');
    expect(empty).not.toHaveElement('.ResourceTable-pagination');

    window.history.replaceState(null, '', '/admin#/things?q=nothing&filter[status]=live');
    const { out: filtered } = await rendered();

    expect(filtered).not.toHaveElement('.ResourceTable-emptyCreate');

    filtered.click('.ResourceTable-emptyClear');
    await settle(filtered);

    expect(lastParams()).not.toHaveProperty('filter');
  });

  test.each<[string, (items: ItemList<ResourceAction<Thing>>) => void, string, number]>([
    [
      "the delete action's own text",
      (items) => items.setContent('delete', { ...items.get('delete'), confirm: (count) => `Frees ${count} slot.` }),
      'Frees 1 slot.',
      0,
    ],
    ['a warning when there is no delete action', (items) => items.remove('delete'), '', 1],
  ])('the delete modal shows %s', async (_, change, own, warnings) => {
    const definition = await definitionWith(change).load();
    const dialog = mq(ResourceDeleteModal, modalAttrs({ definition, model: thing('1') }));

    expect(dialog).toContainRaw(own);
    expect(occurrences(dialog, 'core.lib.resource.bulk.delete_confirmation')).toBe(warnings);
  });

  describe('BulkResultModal', () => {
    const result = (action: Partial<ResourceAction<Thing>>, summary: Record<string, unknown>) =>
      mq(BulkResultModal, modalAttrs({ action: { key: 'tag', label: 'Tag', ...action }, summary: { ok: [], failed: [], skipped: [], ...summary } }));

    test('says what the action says, for the number of records', () => {
      const out = result(
        { result: { title: 'Suspension', done: (count) => `${count} users suspended.`, skipped: (count) => `${count} is an admin.` } },
        { ok: [thing('1'), thing('2')], skipped: [thing('4')] }
      );

      expect(out.first('.App-titleControl').textContent).toBe('Suspension');
      expect(out).toContainRaw('2 users suspended.');
      expect(out).toContainRaw('1 is an admin.');
    });

    test('is generic without a result, and names the failed records by reason', () => {
      const error = (error: Record<string, unknown>) => new RequestError(422, JSON.stringify({ errors: [error] }), {} as any, {} as any);
      const denied = { code: 'permission_denied', detail: 'You may not.' };
      const out = result(
        {},
        {
          ok: [thing('1')],
          failed: [
            { model: thing('11'), error: error(denied) },
            { model: thing('12'), error: error(denied) },
            { model: thing('13'), error: error({ detail: 'Locked.' }) },
            { model: thing('14'), error: new Error('network') },
          ],
        }
      );
      const group = (count: number, reason: string, names: string) => text('lib.resource.bulk.result_failed_group', { count, reason }) + names;

      expect(out.first('.App-titleControl').textContent).toBe('Tag');
      expect(out).toContainRaw(text('lib.resource.bulk.result_processed', { count: 1 }));
      expect(out.find('.BulkResultModal-failed details').map((details: Element) => details.textContent)).toEqual([
        group(2, 'You may not.', 'Thing 11Thing 12'),
        group(1, 'Locked.', 'Thing 13'),
        group(1, text('admin.resource.bulk.result_unknown_error'), 'Thing 14'),
      ]);
    });
  });
});
