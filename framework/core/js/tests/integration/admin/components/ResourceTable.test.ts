import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import ResourceTable, { type ColumnData } from '../../../../src/admin/components/resource/ResourceTable';
import ResourceFormModal from '../../../../src/admin/components/resource/ResourceFormModal';
import BulkResultModal from '../../../../src/admin/components/resource/BulkResultModal';
import ResourceActionModal from '../../../../src/admin/components/resource/ResourceActionModal';
import ResourceDeleteModal from '../../../../src/admin/components/resource/ResourceDeleteModal';
import RequestError from '../../../../src/common/utils/RequestError';
import Model from '../../../../src/common/Model';
import ItemList from '../../../../src/common/utils/ItemList';
import { deleteAction, type ResourceAction } from '../../../../src/common/resource/actions';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ColumnPreferences from '../../../../src/common/resource/ColumnPreferences';
import ViewPreferences from '../../../../src/common/resource/ViewPreferences';
import { ConcurrentBulkRunner, type BulkRunner, type BulkSummary } from '../../../../src/common/resource/BulkRunner';
import ResourceListState from '../../../../src/common/resource/ResourceListState';
import {
  BulkDeleteDefinition,
  bootAdmin,
  descriptor,
  fd,
  modalAttrs,
  modalClass,
  occurrences,
  schemaDocument,
} from '../../../unit/common/resource/fixtures';

class Thing extends Model {}

const things = descriptor([fd('name', 'string', { sortable: true }), fd('price', 'number', { sortable: true }), fd('notes', 'string')], {
  sorts: ['name', 'price'],
  filters: [{ key: 'status', kind: 'enum', enum: ['draft', 'live'] }],
  rowAbilities: { edit: 'canEdit', delete: 'canDelete' },
});

/** `Drafts.DELAY`. */
const SEARCH_DELAY = 300;

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

function thing(id: string, attributes: Record<string, unknown> = {}): Thing {
  return app.store.pushObject<Thing>({ type: 'things', id, attributes: { name: `Thing ${id}`, price: Number(id), ...attributes } } as any)!;
}

function results(models: Model[], meta: Record<string, unknown> = {}) {
  return Object.assign([...models], { payload: { data: [], meta, links: {} } });
}

function check(out: any, selector: string, checked: boolean) {
  out.first(selector).checked = checked;
  out.trigger(selector, 'change');
}

function lastParams(find: jest.Mock<any>): Record<string, any> {
  return (find.mock.calls.at(-1) as any)[1];
}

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
    find = jest.fn(() => Promise.resolve(results([thing('1', { canEdit: true, canDelete: true }), thing('2', { canEdit: true, canDelete: false })])));
    jest.spyOn(app.store, 'find').mockImplementation(find as any);
    app.modal.show = jest.fn() as any;
    ColumnPreferences.clear();
    ViewPreferences.clear();
    window.localStorage.clear();
  });

  afterEach(() => jest.restoreAllMocks());

  async function rendered(attrs: Record<string, unknown> = {}) {
    const out = mq(ResourceTable, { definition: new ResourceDefinition<Thing>('things'), ...attrs });

    await flush();
    await flush();
    out.redraw();

    return out;
  }

  test('sortable header cells are clickable and set the sort param', async () => {
    const out = await rendered();

    expect(out).toHaveElement('th[data-column-name=name] button.ResourceTable-sort');
    expect(out).toHaveElement('th[data-column-name=price] button.ResourceTable-sort');
    expect(out).toHaveElementAttr('th[data-column-name=name]', 'aria-sort', 'none');

    out.click('th[data-column-name=price] button');
    await flush();
    out.redraw();

    expect(lastParams(find)).toMatchObject({ sort: 'price' });
    expect(out).toHaveElementAttr('th[data-column-name=price]', 'aria-sort', 'ascending');

    out.click('th[data-column-name=price] button');
    await flush();

    expect(lastParams(find)).toMatchObject({ sort: '-price' });
  });

  test('typing in search debounces, then sets filter[q]', async () => {
    jest.useFakeTimers();

    try {
      const out = mq(ResourceTable, { definition: new ResourceDefinition<Thing>('things') });
      await jest.runAllTimersAsync();
      out.redraw();
      const calls = find.mock.calls.length;

      out.setValue('input.ResourceTable-search', 'kni');
      out.setValue('input.ResourceTable-search', 'knife');
      expect(find.mock.calls.length).toBe(calls);

      await jest.runAllTimersAsync();

      expect(find.mock.calls.length).toBe(calls + 1);
      expect(lastParams(find)).toMatchObject({ filter: { q: 'knife' } });
    } finally {
      jest.useRealTimers();
    }
  });

  test('a searchable type without gambits has no search filters section in the "Filter" panel', async () => {
    const out = await rendered();

    expect(app.search.gambits.for('things')).toHaveLength(0);
    expect(out).toHaveElement('input.ResourceTable-search');
    expect(out).toHaveElement('.ResourceTable-filterPanel .ResourceTable-filterGroup--status');
    expect(out).not.toHaveElement('.ResourceTable-filterGroup--search');
    expect(out).not.toHaveElement('.ResourceTable-searchFilter');
  });

  test('a row with canDelete:false has no delete action', async () => {
    const out = await rendered();

    expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-delete');
    expect(out).toHaveElement('tr[data-id="2"] .ResourceTable-edit');
    expect(out).not.toHaveElement('tr[data-id="2"] .ResourceTable-delete');
  });

  test('passing columns replaces the inferred columns and the actions column', async () => {
    const columns = new ItemList<ColumnData<Thing>>();
    columns.add('label', { name: 'Label', content: (model) => `#${model.id()} ${model.attribute('name')}`, className: 'Thing-label' }, 20);
    columns.add('price', { name: 'Cost', content: (model) => String(model.attribute('price')), sort: 'price' }, 10);

    const out = await rendered({ columns, className: 'Things-grid' });

    expect(out).not.toHaveElement('th[data-column-name=name]');
    expect(out).toHaveElement('th[data-column-name=label]');
    expect(out).toHaveElement('th[data-column-name=price] button.ResourceTable-sort');
    expect(out).toContainRaw('#2 Thing 2');
    expect(out).toContainRaw('Cost');
    expect(out).toHaveElement('td.Thing-label[data-column-name=label]');
    expect(out).toHaveElement('.ResourceTable.Things-grid');
    expect(out).not.toHaveElement('.ResourceTable-actions');
  });

  test('rowAttrs() and containerClassName() add to the row and the container', async () => {
    class MarkedTable extends ResourceTable<Thing> {
      rowAttrs(model: Thing) {
        return { 'data-thing': model.id(), className: 'Thing-row' };
      }

      containerClassName() {
        return 'Things-grid';
      }
    }

    const out = mq(MarkedTable, { definition: new ResourceDefinition<Thing>('things') });
    await flush();
    await flush();
    out.redraw();

    expect(out).toHaveElement('.ResourceTable-container.Things-grid');
    expect(out).toHaveElement('tr.ResourceTable-row.Thing-row[data-id="1"][data-thing="1"]');
  });

  test('each cell has data-column-name set to its ItemList key', async () => {
    const out = await rendered();

    expect(out).toHaveElement('tr[data-id="1"] td[data-column-name=name]');
    expect(out).toHaveElement('tr[data-id="1"] td[data-column-name=price]');
    expect(out).not.toHaveElement('td[data-column-name=notes]');
  });

  test('create and edit open ResourceFormModal', async () => {
    class CreatableDefinition extends ResourceDefinition<Thing> {
      canCreate(): boolean {
        return true;
      }
    }

    const out = await rendered({ definition: new CreatableDefinition('things') });

    out.click('.ResourceTable-create');
    expect(await modalClass((app.modal.show as jest.Mock<any>).mock.calls.at(-1)![0])).toBe(ResourceFormModal);
    expect(app.modal.show).toHaveBeenLastCalledWith(expect.any(Function), expect.objectContaining({ model: null }));

    out.click('tr[data-id="2"] .ResourceTable-edit');
    expect(await modalClass((app.modal.show as jest.Mock<any>).mock.calls.at(-1)![0])).toBe(ResourceFormModal);
    expect(app.modal.show).toHaveBeenLastCalledWith(expect.any(Function), expect.objectContaining({ model: app.store.getById('things', '2') }));
  });

  describe('loading', () => {
    test('the first load shows no rows; a sort keeps the rows on screen until the new page arrives', async () => {
      let resolve!: (value: unknown) => void;
      find.mockImplementationOnce(() => new Promise((settle) => (resolve = settle)));

      const out = mq(ResourceTable, { definition: new ResourceDefinition<Thing>('things') });
      await flush();
      out.redraw();

      expect(out).toHaveElement('.ResourceTable-container--loading');
      expect(out).not.toHaveElement('tr[data-id]');
      expect(out).not.toHaveElement('.ResourceTable-empty');

      resolve(results([thing('1'), thing('2')]));
      await flush();
      out.redraw();

      expect(out).not.toHaveElement('.ResourceTable-container--loading');
      expect(out.find('tr[data-id]')).toHaveLength(2);

      find.mockImplementationOnce(() => new Promise((settle) => (resolve = settle)));
      out.click('th[data-column-name=price] button');
      out.redraw();

      expect(out).toHaveElement('.ResourceTable-container--loading');
      expect(out.find('tr[data-id]')).toHaveLength(2);

      resolve(results([thing('3')]));
      await flush();
      out.redraw();

      expect(out).not.toHaveElement('.ResourceTable-container--loading');
      expect(out.find('tr[data-id]')).toHaveLength(1);
      expect(out).toHaveElement('tr[data-id="3"]');
    });

    test('a page past the last one does not say the list is empty while the last page loads', async () => {
      let resolve!: (value: unknown) => void;
      window.history.replaceState(null, '', '/admin#/things?page=99');
      find
        .mockImplementationOnce(() => Promise.resolve(results([], { page: { total: 45 } })))
        .mockImplementationOnce(() => new Promise((settle) => (resolve = settle)));

      const out = await rendered();

      expect(out).toHaveElement('.ResourceTable-container--loading');
      expect(out).not.toHaveElement('.ResourceTable-empty');

      resolve(results([thing('3')], { page: { total: 45 } }));
      await flush();
      out.redraw();

      expect(out).not.toHaveElement('.ResourceTable-container--loading');
      expect(out).toHaveElement('tr[data-id="3"]');
      expect(window.location.hash).toBe('#/things?page=3');
    });

    test('an empty list still says so while a filter change loads', async () => {
      find.mockImplementation(() => Promise.resolve(results([], { page: { total: 0 } })));
      const out = await rendered();

      expect(out).toHaveElement('.ResourceTable-empty');

      find.mockImplementationOnce(() => new Promise(() => {}));
      out.click('.ResourceTable-filterGroupItem--status button[data-value=live]');
      out.redraw();

      expect(out).toHaveElement('.ResourceTable-container--loading');
      expect(out).toHaveElement('.ResourceTable-empty');
    });

    describe('when a request fails', () => {
      beforeEach(() => {
        jest.spyOn(console, 'error').mockImplementation(() => {});
      });

      const failed = (status: number) => Promise.reject(new RequestError(status, '', { url: '/api/things' } as any, {} as any));

      test('a failed first list request keeps the toolbar and does not say the list is empty; refresh loads the rows', async () => {
        find.mockImplementationOnce(() => failed(500));

        const out = await rendered();

        expect(out).toHaveElement('input.ResourceTable-search');
        expect(out).toHaveElement('.ResourceTable-refresh:not([disabled])');
        expect(out).toHaveElementAttr('.ResourceTable-container', 'aria-busy', 'false');
        expect(out).not.toHaveElement('.LoadingIndicator');
        expect(out).not.toHaveElement('.ResourceTable-empty');

        out.click('.ResourceTable-refresh');
        await flush();
        out.redraw();

        expect(out.find('tr[data-id]')).toHaveLength(2);
      });

      test('a page past the last one does not say the list is empty when the last page fails; refresh loads it', async () => {
        window.history.replaceState(null, '', '/admin#/things?page=99');
        find.mockImplementationOnce(() => Promise.resolve(results([], { page: { total: 45 } }))).mockImplementationOnce(() => failed(500));

        const out = await rendered();

        expect(out).toHaveElement('input.ResourceTable-search');
        expect(out).not.toHaveElement('.LoadingIndicator');
        expect(out).not.toHaveElement('.ResourceTable-empty');

        out.click('.ResourceTable-refresh');
        await flush();
        out.redraw();

        expect(lastParams(find).page).toEqual({ offset: 40, limit: 20 });
        expect(out.find('tr[data-id]')).toHaveLength(2);
      });

      test('a saved filter that the server rejects can be cleared after the table is opened again', async () => {
        const answer = find.getMockImplementation()!;
        find.mockImplementation((...args) => ((args[1] as any).filter?.status ? failed(422) : answer(...args)));

        const first = await rendered();
        first.click('.ResourceTable-filterGroupItem--status button[data-value=live]');
        await flush();

        window.history.replaceState(null, '', '/admin#/things');
        const out = await rendered();

        expect(out).toHaveElement('.ResourceTable-chip--status');
        expect(out).not.toHaveElement('tr[data-id]');

        out.click('.ResourceTable-clearFilters');
        await flush();
        out.redraw();

        expect(out).not.toHaveElement('.ResourceTable-chip--status');
        expect(out.find('tr[data-id]')).toHaveLength(2);
      });

      const expectNeutralError = (out: any) => {
        const text = out.first('.ResourceTable-error').textContent;

        expect(text).toBe(app.translator.trans('core.admin.resource.table.load_error', {}, true));
        expect(text).not.toMatch(/permission/i);
      };

      test('a refused descriptor request shows an error box that names the missing permission, in place of the table', async () => {
        clearDescriptorCache();
        find.mockImplementation(() => failed(403));

        const out = await rendered();

        expect(out.first('.ResourceTable-error').textContent).toMatch(/permission/i);
        expect(out).not.toHaveElement('.ResourceTable-toolbar');
      });

      test.each([
        ['a server error', 500],
        ['no connection', 0],
      ])('a descriptor request that fails with %s shows an error box without a word on permissions', async (_, status) => {
        clearDescriptorCache();
        find.mockImplementation(() => failed(status));

        const out = await rendered();

        expectNeutralError(out);
        expect(out).not.toHaveElement('.ResourceTable-toolbar');
      });

      test('a descriptor with a newer schemaVersion shows an error box without a word on permissions', async () => {
        clearDescriptorCache();
        find.mockImplementation(() => Promise.resolve({ payload: schemaDocument({ ...things, schemaVersion: things.schemaVersion + 1 }) }));

        expectNeutralError(await rendered());
      });

      test.each(['fields', 'query'] as const)(
        "an error in the definition's %s() shows an error box without a word on permissions, not an endless loading indicator",
        async (method) => {
          const definition = new ResourceDefinition<Thing>('things');
          jest.spyOn(definition, method).mockImplementation(() => {
            throw new Error(`broken ${method}`);
          });

          const out = await rendered({ definition });

          expectNeutralError(out);
          expect(out).not.toHaveElement('.LoadingIndicator');
        }
      );

      test('a response that cannot be read shows the error box', async () => {
        find.mockImplementation(() => Promise.reject(new TypeError('unreadable response')));

        expectNeutralError(await rendered());
      });
    });
  });

  describe('lifecycle', () => {
    async function instance(attrs: Record<string, unknown> = {}) {
      const oninit = jest.spyOn(ResourceTable.prototype, 'oninit');
      const out = await rendered(attrs);
      const table = oninit.mock.contexts[0] as ResourceTable<Thing>;
      oninit.mockRestore();

      return { out, table };
    }

    test('a failed debounced search leaves no unhandled rejection', async () => {
      const out = await rendered();

      find.mockImplementation(() => Promise.reject(new Error('500')));
      out.setValue('input.ResourceTable-search', 'knife');
      await new Promise((resolve) => setTimeout(resolve, SEARCH_DELAY + 50));
      await flush();
      out.redraw();

      expect(lastParams(find)).toMatchObject({ filter: { q: 'knife' } });
    });

    test('onremove clears the pending search', async () => {
      const { out, table } = await instance();
      const calls = find.mock.calls.length;

      jest.useFakeTimers();

      try {
        out.setValue('input.ResourceTable-search', 'knife');
        table.onremove({} as any);
        await jest.runAllTimersAsync();

        expect(find.mock.calls.length).toBe(calls);
      } finally {
        jest.useRealTimers();
      }
    });

    test('removing the table aborts a running export', async () => {
      const { table } = await instance();

      find.mockImplementation(() => new Promise(() => {}));
      table.exportCsv();

      const controller = table.csv.running!.controller;

      table.onremove({} as any);

      expect(controller.signal.aborted).toBe(true);
    });

    test('a running export shows its progress in the toolbar and cancels from there', async () => {
      const { out, table } = await instance();

      find.mockImplementation(() => new Promise(() => {}));
      table.exportCsv();
      out.redraw();

      expect(out).toHaveElement('.ResourceTable-toolbarActions .ResourceTable-exportProgress');
      expect(out).toHaveElement('.ResourceTable-export[disabled]');

      const controller = table.csv.running!.controller;
      out.click('.ResourceTable-exportProgress');

      expect(controller.signal.aborted).toBe(true);
    });

    test('a failed export shows the export_error alert and clears the progress', async () => {
      const { out, table } = await instance();
      const show = jest.spyOn(app.alerts, 'show').mockImplementation(() => 0 as any);
      jest.spyOn(console, 'error').mockImplementation(() => {});

      find.mockImplementation(() => Promise.reject(new Error('500')));
      const pending = table.exportCsv();
      out.redraw();

      expect(out).toHaveElement('.ResourceTable-exportProgress');

      await pending;
      out.redraw();

      expect(show).toHaveBeenCalledWith({ type: 'error' }, expect.anything());
      expect(show.mock.calls.at(-1)![1]).toEqual(app.translator.trans('core.admin.resource.table.export_error'));
      expect(table.csv.running).toBeNull();
      expect(out).not.toHaveElement('.ResourceTable-exportProgress');
    });
  });

  describe('column toggles', () => {
    function toggle(out: any, key: string, visible: boolean) {
      const selector = `.ResourceTable-columnToggle input[name="${key}"]`;
      out.first(selector).checked = visible;
      out.trigger(selector, 'change');
    }

    function customColumns(): ItemList<ColumnData<Thing>> {
      const columns = new ItemList<ColumnData<Thing>>();
      columns.add('label', { name: 'Label', content: (model) => `#${model.id()}`, toggleable: false }, 30);
      columns.add('name', { name: 'Name', content: (model) => String(model.attribute('name')) }, 20);
      columns.add('price', { name: 'Price', content: (model) => String(model.attribute('price')), hidden: true }, 10);

      return columns;
    }

    test('toggling a column off hides its header and cells and persists the choice', async () => {
      const out = await rendered();

      expect(out).toHaveElement('.ResourceTable-columnToggle input[name="price"]:checked');

      toggle(out, 'price', false);

      expect(out).not.toHaveElement('th[data-column-name=price]');
      expect(out).not.toHaveElement('td[data-column-name=price]');
      expect(out).toHaveElement('td[data-column-name=name]');
      expect(out).not.toHaveElement('.ResourceTable-columnToggle input[name="price"]:checked');

      toggle(out, 'price', true);

      expect(out).toHaveElement('td[data-column-name=price]');
      expect(ColumnPreferences.load('things')).toEqual(new Map([['price', true]]));
    });

    test('a column with toggleable:false has no checkbox', async () => {
      const out = await rendered({ columns: customColumns() });

      expect(out).toHaveElement('th[data-column-name=label]');
      expect(out).not.toHaveElement('.ResourceTable-columnToggle input[name="label"]');
      expect(out).toHaveElement('.ResourceTable-columnToggle input[name="name"]');
    });

    test('a hidden:true column starts hidden', async () => {
      const out = await rendered({ columns: customColumns() });

      expect(out).not.toHaveElement('th[data-column-name=price]');
      expect(out).not.toHaveElement('td[data-column-name=price]');
      expect(out).toHaveElement('.ResourceTable-columnToggle input[name="price"]');
      expect(out).not.toHaveElement('.ResourceTable-columnToggle input[name="price"]:checked');

      toggle(out, 'price', true);

      expect(out).toHaveElement('td[data-column-name=price]');
      expect(ColumnPreferences.load('things')).toEqual(new Map([['price', true]]));
    });

    test('a hidden:true column added after the user made a choice starts hidden', async () => {
      ColumnPreferences.save('things', new Map([['name', false]]));

      const out = await rendered({ columns: customColumns() });

      expect(out).not.toHaveElement('th[data-column-name=name]');
      expect(out).not.toHaveElement('th[data-column-name=price]');
      expect(out).toHaveElement('th[data-column-name=label]');
      expect(out).not.toHaveElement('.ResourceTable-columnToggle input[name="price"]:checked');
    });

    test('a stored key for a removed column is ignored', async () => {
      ColumnPreferences.save(
        'things',
        new Map([
          ['gone', false],
          ['price', false],
          ['label', false],
        ])
      );

      const out = await rendered({ columns: customColumns() });

      expect(out).not.toHaveElement('th[data-column-name=gone]');
      expect(out).not.toHaveElement('th[data-column-name=price]');
      // Not toggleable.
      expect(out).toHaveElement('th[data-column-name=label]');
      expect(out).toHaveElement('th[data-column-name=name]');

      toggle(out, 'name', false);

      expect(ColumnPreferences.load('things')).toEqual(
        new Map([
          ['gone', false],
          ['price', false],
          ['label', false],
          ['name', false],
        ])
      );
    });

    test("a column that is absent for a while keeps the user's choice", async () => {
      ColumnPreferences.save('things', new Map([['name', false]]));

      const out = await rendered({ columns: customColumns().remove('name') });

      toggle(out, 'price', true);

      expect(ColumnPreferences.load('things')).toEqual(
        new Map([
          ['name', false],
          ['price', true],
        ])
      );

      const back = await rendered({ columns: customColumns() });

      expect(back).not.toHaveElement('th[data-column-name=name]');
      expect(back).toHaveElement('th[data-column-name=price]');
    });
  });

  test('the actions column is the last column, not toggleable', async () => {
    const out = await rendered();

    expect(out).toHaveElement('th.ResourceTable-actions[data-column-name=actions] .visually-hidden');
    expect(out).toHaveElement('tr[data-id="1"] td.ResourceTable-actions[data-column-name=actions] .ResourceTable-edit');
    expect(out).not.toHaveElement('.ResourceTable-columnToggle input[name="actions"]');
  });

  describe('export', () => {
    test('the export button follows canExport()', async () => {
      expect(await rendered()).toHaveElement('.ResourceTable-export');

      class NoExport extends ResourceDefinition<Thing> {
        canExport(): boolean {
          return false;
        }
      }

      expect(await rendered({ definition: new NoExport('things') })).not.toHaveElement('.ResourceTable-export');
    });

    async function exportedHeader(out: any): Promise<string> {
      jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
      URL.revokeObjectURL = jest.fn();

      const file = await new Promise<Blob>((resolve) => {
        URL.createObjectURL = jest.fn((blob: Blob) => {
          resolve(blob);
          return 'blob:x';
        }) as any;

        out.click('.ResourceTable-export');
      });

      const content = await new Promise<string>((resolve) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result as string);
        reader.readAsText(file);
      });

      return content.split('\r\n')[0];
    }

    class HiddenPrice extends ResourceDefinition<Thing> {
      fields() {
        const fields = super.fields();
        fields.setContent('price', { ...fields.get('price'), column: { hidden: true } });

        return fields;
      }
    }

    test('a hidden:true column is exported once the user shows it', async () => {
      const out = await rendered({ definition: new HiddenPrice('things') });

      expect(await exportedHeader(out)).toBe('"Name"');

      check(out, '.ResourceTable-columnToggle input[name="price"]', true);

      expect(await exportedHeader(out)).toBe('"Name","Price"');
    });

    test('a column the user hid is not exported', async () => {
      const out = await rendered();

      check(out, '.ResourceTable-columnToggle input[name="price"]', false);

      expect(await exportedHeader(out)).toBe('"Name"');
    });
  });

  describe('bulk select', () => {
    class BulkDefinition extends ResourceDefinition<Thing> {
      resourceActions() {
        return super
          .resourceActions()
          .add('archive', { key: 'archive', label: 'Archive', className: 'Things-archive', scope: 'bulk', run: () => Promise.resolve() });
      }
    }

    async function confirmAction() {
      const [modal, attrs] = (app.modal.show as jest.Mock).mock.calls.at(-1) as [any, any];

      expect(await modalClass(modal)).toBe(ResourceActionModal);

      const out = mq(ResourceActionModal, { state: {}, animateShow: () => {}, animateHide: jest.fn(), ...attrs });
      out.trigger('form', 'submit', {} as Event);
      await flush();
      await flush();

      return out;
    }

    test('with no bulk actions there is no checkbox column', async () => {
      const out = await rendered();

      expect(out).not.toHaveElement('.ResourceTable-selectAll');
      expect(out).not.toHaveElement('.ResourceTable-select');
      expect(out).not.toHaveElement('.ResourceTable-batchBar');
    });

    test('with one bulk action there is a checkbox per row', async () => {
      const out = await rendered({ definition: new BulkDefinition('things') });

      expect(out).toHaveElement('th .ResourceTable-selectAll');
      expect(out).toHaveElement('tr[data-id="1"] input.ResourceTable-select');
      expect(out).toHaveElement('tr[data-id="2"] input.ResourceTable-select');
      expect(out).not.toHaveElement('.ResourceTable-batchBar');
    });

    test('select-all selects the current page only', async () => {
      const definition = new BulkDefinition('things');
      const state = new ResourceListState<Thing>(definition);
      const out = await rendered({ definition, state });

      // Another page's record, already in the store.
      thing('9');

      check(out, '.ResourceTable-selectAll', true);

      expect([...state.selection.ids].sort()).toEqual(['1', '2']);
      expect(out).toHaveElement('tr[data-id="1"] input.ResourceTable-select:checked');
      expect(out).toHaveElement('tr[data-id="2"] input.ResourceTable-select:checked');

      check(out, 'tr[data-id="2"] input.ResourceTable-select', false);

      expect([...state.selection.ids]).toEqual(['1']);
      expect(out).not.toHaveElement('.ResourceTable-selectAll:checked');

      check(out, '.ResourceTable-selectAll', false);

      expect(state.selection.ids.size).toBe(0);
    });

    test('changing page clears the selection', async () => {
      find.mockImplementation(() =>
        Promise.resolve(Object.assign([thing('1'), thing('2')], { payload: { data: [], meta: {}, links: { next: 'https://example.test/next' } } }))
      );

      const definition = new BulkDefinition('things');
      const state = new ResourceListState<Thing>(definition);
      const out = await rendered({ definition, state });

      check(out, 'tr[data-id="1"] input.ResourceTable-select', true);
      expect(state.selection.ids.size).toBe(1);

      out.click('.ResourceTable-next');
      await flush();
      out.redraw();

      expect(state.currentPage()).toBe(2);
      expect(state.selection.ids.size).toBe(0);
      expect(out).not.toHaveElement('input.ResourceTable-select:checked');
    });

    test('the bulk actions are built once per redraw', async () => {
      const definition = new BulkDefinition('things');
      const resourceActions = jest.spyOn(definition, 'resourceActions');
      const out = await rendered({ definition });

      resourceActions.mockClear();
      out.redraw();

      expect(resourceActions).toHaveBeenCalledTimes(1);
    });

    test("the table's bulkRunner() runs its bulk actions", async () => {
      const runner: BulkRunner = { run: jest.fn(() => Promise.resolve({ ok: [], failed: [] })) as any };

      class RunnerTable extends ResourceTable<Thing> {
        bulkRunner(): BulkRunner {
          return runner;
        }
      }

      const out = mq(RunnerTable, { definition: new BulkDefinition('things') });
      await flush();
      await flush();
      out.redraw();

      check(out, 'tr[data-id="1"] input.ResourceTable-select', true);
      out.click('.ResourceTable-batchBar .Things-archive');
      await flush();

      expect(runner.run).toHaveBeenCalledTimes(1);
    });

    test('a bulk delete whose reload fails leaves no unhandled rejection', async () => {
      const out = await rendered({ definition: new BulkDeleteDefinition<Thing>('things') });
      app.request = jest.fn(() => Promise.resolve()) as any;
      find.mockImplementation(() => Promise.reject(new Error('500')));

      check(out, 'tr[data-id="1"] input.ResourceTable-select', true);
      out.click('.ResourceTable-batchBar .ResourceTable-bulkDelete');
      await confirmAction();
      await flush();
      await new Promise((resolve) => setTimeout(resolve, 10));

      expect(await modalClass((app.modal.show as jest.Mock<any>).mock.calls.at(-1)![0])).toBe(BulkResultModal);
    });

    test('select-all picks the deletable rows only, and a bulk delete deletes them', async () => {
      find.mockImplementation(() =>
        Promise.resolve(results([thing('1', { canDelete: true }), thing('2', { canDelete: false }), thing('3', { canDelete: true, name: 'Third' })]))
      );

      const out = await rendered({ definition: new BulkDeleteDefinition<Thing>('things') });
      const request = jest.fn((_options: any) => Promise.resolve());
      app.request = request as any;
      const confirm = jest.spyOn(window, 'confirm');

      check(out, '.ResourceTable-selectAll', true);

      expect(out).toHaveElement('tr[data-id="2"] input.ResourceTable-select[disabled]');
      expect(out).not.toHaveElement('tr[data-id="2"] input.ResourceTable-select:checked');
      expect(out).toHaveElement('.ResourceTable-selectAll:checked');

      out.click('.ResourceTable-batchBar .ResourceTable-bulkDelete');

      expect(request).not.toHaveBeenCalled();

      const dialog = await confirmAction();

      expect(dialog).toContainRaw(app.translator.trans('core.lib.resource.bulk.delete_confirmation_title', { count: 2 }, true));
      expect(confirm).not.toHaveBeenCalled();

      const deletes = request.mock.calls.map(([options]) => options).filter((options) => options.method === 'DELETE');
      expect(deletes.map((options) => options.url).sort()).toEqual(['https://example.test/api/things/1', 'https://example.test/api/things/3']);

      expect(await modalClass((app.modal.show as jest.Mock<any>).mock.calls.at(-1)![0])).toBe(BulkResultModal);

      const summary = (app.modal.show as jest.Mock).mock.calls.at(-1)![1] as { summary: BulkSummary<Thing> };
      expect(summary.summary.ok.map((model) => model.id())).toEqual(['1', '3']);
      expect(summary.summary.failed).toEqual([]);
      expect(summary.summary.skipped).toEqual([]);

      const modal = mq(BulkResultModal, { state: {}, animateShow: (cb: () => void) => cb(), animateHide: jest.fn(), ...summary });

      expect(modal).toHaveElementAttr('.BulkResultModal-done', 'data-count', '2');
      expect(modal).not.toHaveElement('.BulkResultModal-skipped');
      expect(modal).not.toHaveElement('.BulkResultModal-failed');

      expect(find.mock.calls.length).toBeGreaterThan(1);
    });
  });
  describe('layout', () => {
    class ArchiveDefinition extends ResourceDefinition<Thing> {
      resourceActions() {
        return super
          .resourceActions()
          .add('archive', { key: 'archive', label: 'Archive', icon: 'fas fa-archive', scope: 'bulk', run: () => Promise.resolve() });
      }
    }

    test('selecting rows replaces the toolbar with the batch bar in place; Cancel brings the toolbar back', async () => {
      const out = await rendered({ definition: new ArchiveDefinition('things') });

      expect(out.find('.ResourceTable-toolbar')).toHaveLength(1);
      expect(out).not.toHaveElement('.ResourceTable-batchBar');
      expect(out.first('.ResourceTable-status[aria-live=polite]').textContent).toBe('');

      check(out, 'tr[data-id="1"] input.ResourceTable-select', true);
      check(out, 'tr[data-id="2"] input.ResourceTable-select', true);

      expect(out.find('.ResourceTable-toolbar')).toHaveLength(1);
      expect(out).toHaveElement('.ResourceTable-toolbar.ResourceTable-batchBar[role=group]');
      expect(out).not.toHaveElement('.ResourceTable-toolbarView');
      expect(out.first('.ResourceTable-batchCount').textContent).toBe(app.translator.trans('core.admin.resource.table.selected', { count: 2 }, true));
      expect(out.first('.ResourceTable-status').textContent).toBe(app.translator.trans('core.admin.resource.table.selected', { count: 2 }, true));
      expect(out).toHaveElement('.ResourceTable-batchActions .ResourceTable-bulkArchive.ResourceTable-batchButton');
      expect(out).toHaveElement('.ResourceTable-batchActions .ResourceTable-batchDivider + .ResourceTable-batchCancel');

      out.click('.ResourceTable-batchCancel');

      expect(out).not.toHaveElement('.ResourceTable-batchBar');
      expect(out).toHaveElement('.ResourceTable-toolbarView');
      expect(out).not.toHaveElement('input.ResourceTable-select:checked');
    });

    test('every row has one labelled overflow menu: edit first, then a separator and the destructive delete', async () => {
      const out = await rendered();

      expect(out.find('tr[data-id="1"] .ResourceTable-rowMenu')).toHaveLength(1);
      expect(out).toHaveElementAttr(
        'tr[data-id="1"] .ResourceTable-rowMenu .Dropdown-toggle',
        'aria-label',
        app.translator.trans('core.admin.resource.table.row_actions_label', { name: 'Thing 1' }, true)
      );
      expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-rowMenu .Dropdown-toggle .fa-ellipsis-h');
      expect(out.find('tr[data-id="1"] .ResourceTable-rowMenu .Dropdown-menu > li').map((item: any) => item.className)).toEqual([
        'item-edit',
        'Dropdown-separator',
        'item-delete',
      ]);
      expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-delete.ResourceTable-menuAction--danger');
      // Row 2 may only be edited.
      expect(out).not.toHaveElement('tr[data-id="2"] .Dropdown-separator');
    });

    test('a row with no applicable action has an empty actions cell', async () => {
      find.mockImplementation(() => Promise.resolve(results([thing('1', { canEdit: false, canDelete: false })])));

      const out = await rendered();

      expect(out).toHaveElement('tr[data-id="1"] td[data-column-name=actions]');
      expect(out).not.toHaveElement('tr[data-id="1"] .ResourceTable-rowMenu');
    });

    test("a list with a total of several pages shows core's Pagination, which navigates", async () => {
      find.mockImplementation(() => Promise.resolve(results([thing('1'), thing('2')], { page: { total: 45 } })));
      window.history.replaceState(null, '', '/admin#/things?page=2');

      const definition = new ResourceDefinition<Thing>('things');
      const state = new ResourceListState<Thing>(definition, { pageSize: 20 });
      const out = await rendered({ definition, state });

      expect(out).toHaveElement('.ResourceTable-pagination .Pagination');
      expect(out).not.toHaveElement('.ResourceTable-prevNext');
      expect(out).toHaveElementAttr('.Pagination-input', 'value', '2');
      expect(out.first('.Pagination-pageNumber').textContent).toContain(
        app.translator.trans('core.lib.pagination.page_counter', { current: '', total: 3 }, true)
      );

      out.click('.Pagination-next');
      await flush();

      expect(state.currentPage()).toBe(3);
      expect(lastParams(find)).toMatchObject({ page: { offset: 40, limit: 20 } });
    });

    test('a list without a total shows previous/next', async () => {
      find.mockImplementation(() =>
        Promise.resolve(Object.assign([thing('1'), thing('2')], { payload: { data: [], meta: {}, links: { next: 'https://example.test/next' } } }))
      );

      const out = await rendered();

      expect(out).toHaveElement('.ResourceTable-pagination.ResourceTable-prevNext');
      expect(out).not.toHaveElement('.Pagination');
      expect(out).toHaveElement('.ResourceTable-prev[disabled]');
      expect(out).not.toHaveElement('.ResourceTable-next[disabled]');
      expect(out.first('.ResourceTable-page').textContent).toBe(app.translator.trans('core.admin.resource.table.page', { page: 1 }, true));
    });

    test('a single page shows no pagination', async () => {
      find.mockImplementation(() => Promise.resolve(results([thing('1'), thing('2')], { page: { total: 2 } })));

      const out = await rendered();

      expect(out).toHaveElement('tr[data-id="1"]');
      expect(out).not.toHaveElement('.ResourceTable-pagination');
    });

    test('the empty state offers create; with a search it offers "Clear filters", which clears the search', async () => {
      find.mockImplementation(() => Promise.resolve(results([], { page: { total: 0 } })));

      const empty = await rendered();

      expect(empty).toHaveElement('.ResourceTable-emptyState');
      expect(empty).toContainRaw(app.translator.trans('core.admin.resource.table.empty_title', {}, true));
      expect(empty).toHaveElement('.ResourceTable-emptyState .ResourceTable-emptyCreate');
      expect(empty).not.toHaveElement('.ResourceTable-pagination');

      window.history.replaceState(null, '', '/admin#/things?q=nothing');
      const filtered = await rendered();

      expect(filtered).toContainRaw(app.translator.trans('core.admin.resource.table.no_results_title', {}, true));
      expect(filtered).not.toHaveElement('.ResourceTable-emptyCreate');

      filtered.click('.ResourceTable-emptyClear');
      await flush();
      await flush();

      expect(lastParams(find).filter ?? {}).not.toHaveProperty('q');
    });
  });

  describe('declarative actions', () => {
    const abilities = descriptor([fd('name', 'string'), fd('price', 'number')], { rowAbilities: { edit: 'mayEdit', delete: 'mayDelete' } });

    async function withAbilities(definition: ResourceDefinition<Thing> = new BulkDeleteDefinition<Thing>('things')) {
      clearDescriptorCache();
      app.request = jest.fn(() => Promise.resolve(schemaDocument(abilities))) as any;
      (app.store.find as any).mockRestore();
      await new ResourceDefinition('things').load();
      jest.spyOn(app.store, 'find').mockImplementation(find as any);
      find.mockImplementation(() =>
        Promise.resolve(
          results([
            thing('1', { mayEdit: true, mayDelete: true, canEdit: false, canDelete: false }),
            thing('2', { mayEdit: false, mayDelete: false, canEdit: true, canDelete: true }),
          ])
        )
      );

      return rendered({ definition });
    }

    function lastModal(): [any, any] {
      return (app.modal.show as jest.Mock).mock.calls.at(-1) as [any, any];
    }

    test('the built-in delete is on rows only by default: no checkbox column', async () => {
      const out = await withAbilities(new ResourceDefinition<Thing>('things'));

      expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-delete');
      expect(out).not.toHaveElement('th .ResourceTable-selectAll');
      expect(out).not.toHaveElement('.ResourceTable-bulkDelete');
    });

    test('a row action running for a record shows loading on that row only and ignores a second click', async () => {
      let finish: () => void = () => {};
      const run = jest.fn(() => new Promise<void>((resolve) => (finish = resolve)));

      class PingDefinition extends ResourceDefinition<Thing> {
        resourceActions() {
          return super.resourceActions().add('ping', { key: 'ping', label: 'Ping', scope: 'row', run });
        }
      }

      const out = await withAbilities(new PingDefinition('things'));

      out.click('tr[data-id="1"] .ResourceTable-ping');
      out.redraw();

      expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-ping.loading');
      expect(out).not.toHaveElement('tr[data-id="2"] .ResourceTable-ping.loading');

      out.click('tr[data-id="1"] .ResourceTable-ping');
      expect(run).toHaveBeenCalledTimes(1);

      finish();
      await flush();
      out.redraw();

      expect(out).not.toHaveElement('tr[data-id="1"] .ResourceTable-ping.loading');
    });

    test('ResourceActionModal confirms and runs an action without fields on an unloaded definition', async () => {
      const run = jest.fn(() => Promise.resolve());
      const model = thing('1');
      const dialog = mq(ResourceActionModal, {
        state: {},
        animateShow: () => {},
        animateHide: jest.fn(),
        definition: new ResourceDefinition<Thing>('things'),
        action: { key: 'ping', label: 'Ping', confirm: 'Ping it?', run },
        models: [model],
        context: { list: { gotoAfterRemoval: () => Promise.resolve() }, runner: new ConcurrentBulkRunner(), showResult: () => {} },
      });

      expect(dialog.first('.App-titleControl').textContent).toBe('Ping');
      expect(dialog.first('.ResourceActionModal-confirmation').textContent).toBe('Ping it?');

      dialog.trigger('form', 'submit', {} as Event);
      await flush();

      expect(run).toHaveBeenCalledWith(model, {});
    });

    test('an action with only confirmTitle asks in the title and leaves the generic question out', async () => {
      const run = jest.fn(() => Promise.resolve());

      class ArchiveDefinition extends ResourceDefinition<Thing> {
        resourceActions() {
          return super
            .resourceActions()
            .add('archive', { key: 'archive', label: 'Archive', confirmTitle: (count: number) => `Archive ${count} things?`, scope: 'bulk', run });
        }
      }

      const out = await withAbilities(new ArchiveDefinition('things'));

      check(out, '.ResourceTable-selectAll', true);
      out.click('.ResourceTable-batchBar .ResourceTable-bulkArchive');

      expect(run).not.toHaveBeenCalled();

      const dialog = mq(ResourceActionModal, { state: {}, animateShow: () => {}, animateHide: jest.fn(), ...lastModal()[1] });

      expect(dialog.first('.App-titleControl').textContent).toBe('Archive 2 things?');
      expect(dialog).not.toHaveElement('.ResourceActionModal-confirmation');
      expect(dialog.first('.ResourceActionModal-submit').textContent).toBe('Archive');
    });

    test('ResourceActionModal builds the form inputs once, not per redraw', async () => {
      const definition = await new ResourceDefinition<Thing>('things').load();
      const formInputs = jest.spyOn(definition, 'formInputs');
      const action = {
        key: 'tag',
        label: 'Tag',
        fields: () => new ItemList<any>().add('note', { label: 'Note', input: { type: 'text' } }),
        run: () => Promise.resolve(),
      };
      const dialog = mq(ResourceActionModal, {
        state: {},
        animateShow: () => {},
        animateHide: jest.fn(),
        definition,
        action,
        models: [thing('1')],
        context: { list: {}, runner: {}, showResult: () => {} },
      });

      dialog.redraw();
      dialog.redraw();

      expect(dialog).toHaveElement('input[name=note]');
      expect(formInputs).toHaveBeenCalledTimes(1);
    });

    test('without rowAbilities there is no edit or delete action', async () => {
      clearDescriptorCache();
      app.request = jest.fn(() => Promise.resolve(schemaDocument(descriptor([fd('name', 'string')])))) as any;
      (app.store.find as any).mockRestore();
      await new ResourceDefinition('things').load();
      jest.spyOn(app.store, 'find').mockImplementation(find as any);

      const out = await rendered({ definition: new ResourceDefinition<Thing>('things') });

      expect(out).toHaveElement('tr[data-id="1"]');
      expect(out).not.toHaveElement('.ResourceTable-edit');
      expect(out).not.toHaveElement('.ResourceTable-delete');
      expect(out).not.toHaveElement('th .ResourceTable-selectAll');
    });

    test('edit and delete follow rowAbilities, not canEdit/canDelete; a bulk delete adds the checkbox column', async () => {
      const out = await withAbilities();

      expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-edit');
      expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-delete');
      expect(out).not.toHaveElement('tr[data-id="2"] .ResourceTable-edit');
      expect(out).not.toHaveElement('tr[data-id="2"] .ResourceTable-delete');
      expect(out).toHaveElement('th .ResourceTable-selectAll');
      expect(out).toHaveElement('tr[data-id="2"] input.ResourceTable-select[disabled]');
      expect(out).toHaveElementAttr(
        'tr[data-id="2"] input.ResourceTable-select',
        'title',
        app.translator.trans('core.admin.resource.table.not_selectable', { name: 'Thing 2' }, true)
      );

      check(out, '.ResourceTable-selectAll', true);

      expect(out).toHaveElement('.ResourceTable-batchBar .ResourceTable-bulkDelete');
    });

    test('a row delete opens the delete modal; a bulk delete confirms in ResourceActionModal; select-all leaves the other row out', async () => {
      const out = await withAbilities();

      out.click('tr[data-id="1"] .ResourceTable-delete');

      const [deleteModal, deleteAttrs] = lastModal();
      expect(await modalClass(deleteModal)).toBe(ResourceDeleteModal);
      expect(deleteAttrs.model.id()).toBe('1');

      check(out, '.ResourceTable-selectAll', true);
      out.click('.ResourceTable-batchBar .ResourceTable-bulkDelete');

      const [modal, attrs] = lastModal();
      expect(await modalClass(modal)).toBe(ResourceActionModal);

      const dialog = mq(ResourceActionModal, { state: {}, animateShow: () => {}, animateHide: jest.fn(), ...attrs });
      expect(dialog).toContainRaw(app.translator.trans('core.lib.resource.bulk.delete_confirmation_title', { count: 1 }, true));
      expect(attrs.models.map((model: Thing) => model.id())).toEqual(['1']);
      expect(dialog).not.toHaveElement('.ResourceActionModal-skipped');
    });

    test.each([
      ['the built-in delete', () => {}],
      ['a removed delete', (items: ItemList<any>) => items.remove('delete')],
      ['a delete without a confirm text', (items: ItemList<any>) => items.setContent('delete', { ...items.get('delete'), confirm: undefined })],
    ])('with %s, the delete modal says once that it cannot be undone', async (_case, change) => {
      class ChangedDefinition extends ResourceDefinition<Thing> {
        resourceActions() {
          const items = super.resourceActions();
          change(items);

          return items;
        }
      }

      const definition = await new ChangedDefinition('things').load();
      const dialog = mq(ResourceDeleteModal, modalAttrs({ definition, model: thing('1') }));

      expect(dialog.first('.ResourceDeleteModal-confirmation strong').textContent).toBe('Thing 1');
      expect(occurrences(dialog, 'core.lib.resource.bulk.delete_confirmation')).toBe(1);
    });

    test("the delete modal shows the delete action's confirm text for one record", async () => {
      class CountedDefinition extends ResourceDefinition<Thing> {
        resourceActions() {
          const items = super.resourceActions();

          return items.setContent('delete', { ...items.get('delete'), confirm: (count) => `Frees ${count} slot.` });
        }
      }

      const definition = await new CountedDefinition('things').load();
      const dialog = mq(ResourceDeleteModal, modalAttrs({ definition, model: thing('1') }));

      expect(dialog).toContainRaw('Frees 1 slot.');
      expect(occurrences(dialog, 'core.lib.resource.bulk.delete_confirmation')).toBe(0);
    });

    test("a custom action's fields are collected in the modal and passed to run()", async () => {
      const run = jest.fn((_model: Thing, _values: Record<string, unknown>) => Promise.resolve());
      let tagStream: ((value?: unknown) => unknown) | null = null;

      class TagDefinition extends ResourceDefinition<Thing> {
        resourceActions() {
          const items = super.resourceActions();

          items.add('tag', {
            key: 'tag',
            label: 'Tag',
            icon: 'fas fa-tag',
            applies: (model: Thing) => model.id() === '1',
            fields: () =>
              new ItemList<any>()
                .add('note', { label: 'Note', input: { type: 'text' }, value: () => 'none' })
                .add('tag', { label: 'Tag name', input: (ctx: any) => ((tagStream = ctx.stream), m('span.TagInput')) }),
            run,
          });

          return items;
        }
      }

      const out = await withAbilities(new TagDefinition('things'));

      expect(out).toHaveElement('tr[data-id="1"] .ResourceTable-tag');
      expect(out).not.toHaveElement('tr[data-id="2"] .ResourceTable-tag');

      check(out, '.ResourceTable-selectAll', true);
      out.click('.ResourceTable-batchBar .ResourceTable-bulkTag');

      const [, attrs] = lastModal();
      const done = jest.fn();
      const dialog = mq(ResourceActionModal, { state: {}, animateShow: () => {}, animateHide: jest.fn(), ...attrs, ondone: done });

      expect(dialog).toHaveElement('.ResourceActionModal-field--note input');
      expect(dialog).toHaveElement('.ResourceActionModal-field--tag .TagInput');
      tagStream!('red');
      dialog.trigger('form', 'submit', {} as Event);
      await flush();
      await flush();

      expect(run).toHaveBeenCalledTimes(1);
      expect(run.mock.calls[0][0].id()).toBe('1');
      expect(run.mock.calls[0][1]).toEqual({ note: 'none', tag: 'red' });

      const [result, resultAttrs] = lastModal();
      expect(await modalClass(result)).toBe(BulkResultModal);
      expect(resultAttrs.action.key).toBe('tag');
      expect(resultAttrs.summary.skipped).toEqual([]);
      expect(done).toHaveBeenCalledWith(resultAttrs.summary);
    });

    test('a non-destructive action without confirm or fields runs without a modal', async () => {
      const run = jest.fn(() => Promise.resolve());

      class TouchDefinition extends ResourceDefinition<Thing> {
        resourceActions() {
          return super.resourceActions().add('touch', { key: 'touch', label: 'Touch', scope: 'bulk' as const, run });
        }
      }

      const out = await withAbilities(new TouchDefinition('things'));

      expect(out).not.toHaveElement('tr .ResourceTable-touch');

      check(out, '.ResourceTable-selectAll', true);
      out.click('.ResourceTable-batchBar .ResourceTable-bulkTouch');
      await flush();

      expect(run).toHaveBeenCalledTimes(2);
      expect(await modalClass(lastModal()[0])).toBe(BulkResultModal);
    });

    describe('BulkResultModal', () => {
      const result = (action: ResourceAction<Thing>) =>
        mq(BulkResultModal, modalAttrs({ action, summary: { ok: [thing('1'), thing('2'), thing('3')], failed: [], skipped: [thing('4')] } }));
      const title = (out: any) => out.first('.App-titleControl').textContent;
      const text = (key: string, count: number) => app.translator.trans(`core.lib.resource.bulk.${key}`, { count }, true);

      test('speaks of deleting after the built-in delete', () => {
        const out = result(deleteAction<Thing>('canDelete', 'bulk'));

        expect(title(out)).toBe(text('delete_result_title', 3));
        expect(out).toContainRaw(text('delete_result', 3));
        expect(out).toContainRaw(text('delete_result_skipped', 1));
      });

      test('says what the action says, for the number of records', () => {
        const out = result({
          key: 'suspend',
          label: 'Suspend',
          result: { title: 'Suspension', done: (count) => `${count} users suspended.`, skipped: (count) => `${count} is an admin.` },
        });

        expect(title(out)).toBe('Suspension');
        expect(out).toContainRaw('3 users suspended.');
        expect(out).toContainRaw('1 is an admin.');
      });

      test.each(['tag', 'delete'])('is generic, under the label, for an action without a result, whatever its key (%s)', (key) => {
        const out = result({ key, label: (count) => `Tag ${count}`, result: undefined });

        expect(title(out)).toBe('Tag 3');
        expect(out).toContainRaw(text('result_processed', 3));
        expect(out).toContainRaw(text('result_skipped', 1));
      });
    });

    test('BulkResultModal groups failures by error code, then detail, one line each with the records', () => {
      const error = (errors: unknown[]) => new RequestError(422, JSON.stringify({ errors }), {} as any, {} as any);
      const [denied, alsoDenied, locked, offline] = ['11', '12', '13', '14'].map((id) => thing(id));
      const summary = {
        ok: [],
        skipped: [],
        failed: [
          { model: denied, error: error([{ code: 'permission_denied', detail: 'You may not.' }]) },
          { model: alsoDenied, error: error([{ code: 'permission_denied', detail: 'You may not.' }]) },
          { model: locked, error: error([{ detail: 'Locked.' }]) },
          { model: offline, error: new Error('network') },
        ],
      };

      const modal = mq(BulkResultModal, {
        state: {},
        animateShow: () => {},
        animateHide: jest.fn(),
        summary,
        action: { key: 'tag', label: 'Tag', run: async () => {} },
      });

      expect(modal.find('.BulkResultModal-failed details').length).toBe(3);
      expect(modal).toHaveElementAttr('details[data-key=permission_denied]', 'data-count', '2');
      expect(modal).toContainRaw(app.translator.trans('core.lib.resource.bulk.result_failed_group', { count: 2, reason: 'You may not.' }, true));
      expect(modal).toContainRaw(app.translator.trans('core.lib.resource.bulk.result_failed_group', { count: 1, reason: 'Locked.' }, true));
      expect(modal).toHaveElement('details[data-key=unknown] li[data-id="14"]');
      expect(modal).toContainRaw('Thing 12');
    });
  });
});
