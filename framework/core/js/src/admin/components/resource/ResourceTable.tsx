import app from '../../app';
import Component, { type ComponentAttrs } from '../../../common/Component';
import Alert from '../../../common/components/Alert';
import Button from '../../../common/components/Button';
import Dropdown from '../../../common/components/Dropdown';
import GambitsAutocompleteDropdown from '../../../common/components/GambitsAutocompleteDropdown';
import Icon from '../../../common/components/Icon';
import Input from '../../../common/components/Input';
import LoadingIndicator from '../../../common/components/LoadingIndicator';
import Pagination from '../../../common/components/Pagination';
import Select from '../../../common/components/Select';
import Separator from '../../../common/components/Separator';
import type Model from '../../../common/Model';
import ItemList from '../../../common/utils/ItemList';
import RequestError from '../../../common/utils/RequestError';
import classList from '../../../common/utils/classList';
import extractText from '../../../common/utils/extractText';
import {
  actionLabel,
  isActionRunning,
  isBulkAction,
  isRowAction,
  needsConfirmation,
  executeAction,
  partitionByAction,
} from '../../../common/resource/runAction';
import type { ResourceAction, ResourceActionContext } from '../../../common/resource/actions';
import { ConcurrentBulkRunner, type BulkActionContext, type BulkRunner, type BulkSummary } from '../../../common/resource/BulkRunner';
import ColumnPreferences from '../../../common/resource/ColumnPreferences';
import { renderColumn } from '../../../common/resource/fieldValues';
import type ResourceDefinition from '../../../common/resource/ResourceDefinition';
import ResourceListState from '../../../common/resource/ResourceListState';
import type { Field } from '../../../common/resource/types';
import type Mithril from 'mithril';
import CsvExport from './CsvExport';
import Drafts from './Drafts';
import floatMenus from './floatMenus';
import ordered from './ordered';
import type { ResourceDeleteModalAttrs } from './ResourceDeleteModal';
import ResourceFilterBar from './ResourceFilterBar';
import type ModalManagerState from '../../../common/states/ModalManagerState';

type ModalClass = Parameters<ModalManagerState['show']>[0];

/** Row menu items of destructive actions sit around this priority, below a separator. */
const DESTRUCTIVE_BAND = -10000;

export interface ColumnData<M extends Model = Model> {
  name: Mithril.Children;
  content: (model: M) => Mithril.Children;
  /** A sort of the descriptor. The header is not clickable when the type has no such sort. */
  sort?: string;
  /** Added to the header cell and every body cell. */
  className?: string;
  attrs?: (model: M) => Record<string, unknown>;
  /** Whether the user can hide it in the table settings. Default true. */
  toggleable?: boolean;
  /** Hidden until the user shows it. */
  hidden?: boolean;
  /** The CSV value. Default: the attribute, if the key is a non-relationship field; else the column is left out. */
  csv?: (model: M) => string | number | null;
}

/** Shallow-merge `patch` into the column at `key`, if there is one. */
export function patchColumn<M extends Model>(columns: ItemList<ColumnData<M>>, key: string, patch: Partial<ColumnData<M>>): void {
  if (!columns.has(key)) return;

  columns.setContent(key, { ...columns.get(key), ...patch });
}

export interface ResourceTableAttrs<M extends Model = Model> extends ComponentAttrs {
  definition: ResourceDefinition<M>;
  /** Without one, the table creates its own from `syncUrl` and `pageSize`. */
  state?: ResourceListState<M>;
  /** Sync sort, search, filters and page with the URL. Default true. */
  syncUrl?: boolean;
  pageSize?: number;
  /** Replaces the columns inferred from the descriptor, the `actions` column included. */
  columns?: ItemList<ColumnData<M>>;
  className?: string;
}

/**
 * The admin table for one resource type. Its columns come from the fields of the definition by default,
 * its row and bulk actions from `ResourceDefinition.resourceActions()`.
 */
export default class ResourceTable<M extends Model = Model, Attrs extends ResourceTableAttrs<M> = ResourceTableAttrs<M>> extends Component<Attrs> {
  list!: ResourceListState<M>;
  /** Null until the descriptor is loaded. */
  fields: ItemList<Field<M>> | null = null;
  bar: ResourceFilterBar<M> | null = null;
  loadError: boolean = false;
  /** Whether `loadError` is the server refusing the descriptor for lack of permission. */
  permissionDenied: boolean = false;
  csv!: CsvExport<M>;
  protected unfloatMenus: (() => void) | null = null;

  /** The columns the user explicitly showed or hid; null until first read. */
  protected columnChoices: Map<string, boolean> | null = null;

  protected searchDraft = new Drafts();
  /** Search text that ends in a gambit key awaiting its value (`group:`). Not sent until the user types on. */
  protected heldSearch: string | null = null;
  /** `definition.resourceActions()`, built once per view pass and shared by every row. */
  protected viewResourceActions: ItemList<ResourceAction<M>> | null = null;

  oninit(vnode: Mithril.Vnode<Attrs, this>) {
    super.oninit(vnode);

    const { definition, state, syncUrl, pageSize } = this.attrs;

    this.list = state ?? new ResourceListState<M>(definition, { syncUrl, pageSize });
    this.csv = new CsvExport<M>(this.list);

    definition
      .load()
      .then(() => {
        this.fields = definition.fields();
        this.bar = this.filterBar();
        m.redraw();

        return this.list.load();
      })
      .catch((error) => {
        console.error(`ResourceTable(${definition.type}):`, error);
        // A failed list request has already shown its error; a failed descriptor request shows none.
        this.loadError = !this.bar || !(error instanceof RequestError);
        this.permissionDenied = this.loadError && error instanceof RequestError && error.status === 403;
      })
      .finally(() => m.redraw());
  }

  onremove(vnode: Mithril.VnodeDOM<Attrs, this>) {
    super.onremove(vnode);

    this.searchDraft.discard();
    this.bar?.destroy();
    this.csv.cancel();
  }

  view(): Mithril.Children {
    const className = classList('ResourceTable', `ResourceTable--${this.attrs.definition.type}`, this.attrs.className);

    if (this.loadError) {
      return (
        <div className={classList(className, 'ResourceTable-error')}>
          <Alert type="error" dismissible={false}>
            {this.permissionDenied
              ? app.translator.trans('core.admin.resource.table.permission_denied')
              : app.translator.trans('core.admin.resource.table.load_error')}
          </Alert>
        </div>
      );
    }

    if (!this.fields) {
      return (
        <div className={className}>
          <LoadingIndicator size="large" />
        </div>
      );
    }

    this.viewResourceActions = this.attrs.definition.resourceActions();

    try {
      return <div className={className}>{this.items().toArray()}</div>;
    } finally {
      this.viewResourceActions = null;
    }
  }

  protected currentResourceActions(): ItemList<ResourceAction<M>> {
    return this.viewResourceActions ?? this.attrs.definition.resourceActions();
  }

  items(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const count = this.list.selectedModels().length;

    items.add(
      'toolbar',
      count ? (
        <div
          className="ResourceTable-toolbar ResourceTable-batchBar"
          role="group"
          aria-label={app.translator.trans('core.admin.resource.table.bulk_label', {}, true)}
        >
          {this.batchItems().toArray()}
        </div>
      ) : (
        <div className="ResourceTable-toolbar">{this.toolbarItems().toArray()}</div>
      ),
      100
    );

    items.add(
      'status',
      <div className="ResourceTable-status visually-hidden" role="status" aria-live="polite">
        {count ? app.translator.trans('core.admin.resource.table.selected', { count }) : null}
      </div>,
      90
    );

    const tags = this.bar?.chips();

    if (tags) items.add('filterTags', <div className="ResourceTable-filterTags">{tags}</div>, 75);

    items.add('table', this.tableView(), 50);
    items.add('pagination', this.paginationView(), 0);

    return items;
  }

  toolbarItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('view', <div className="ResourceTable-toolbarView">{this.viewItems().toArray()}</div>, 100);
    items.add('actions', <div className="ResourceTable-toolbarActions">{this.actionItems().toArray()}</div>, 50);

    return items;
  }

  batchItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const count = this.list.selectedModels().length;

    items.add(
      'count',
      <span className="ResourceTable-batchCount">{app.translator.trans('core.admin.resource.table.selected', { count })}</span>,
      100
    );

    items.add(
      'actions',
      <div className="ResourceTable-batchActions">
        {this.bulkActionItems().toArray()}
        <span className="ResourceTable-batchDivider" aria-hidden="true" />
        <Button className="Button ResourceTable-batchButton ResourceTable-batchCancel" onclick={() => this.list.clearSelection()}>
          {app.translator.trans('core.admin.resource.table.cancel_selection_button')}
        </Button>
      </div>,
      50
    );

    return items;
  }

  /** While empty, the table has no checkbox column. */
  bulkActions(): ResourceAction<M>[] {
    return ordered(this.currentResourceActions())
      .map(([, action]) => action)
      .filter((action) => isBulkAction(action));
  }

  isSelectable(model: M): boolean {
    return this.bulkActions().some((action) => !action.applies || action.applies(model));
  }

  bulkActionItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    Object.entries(this.currentResourceActions().toObject()).forEach(([key, item]) => {
      const action = item.content as ResourceAction<M>;

      if (isBulkAction(action)) items.add(key, this.bulkActionButton(action), item.priority);
    });

    return items;
  }

  bulkActionButton(action: ResourceAction<M>): Mithril.Children {
    const count = this.list.selectedModels().length;
    const key = action.key.charAt(0).toUpperCase() + action.key.slice(1);

    return (
      <Button
        className={classList('Button', 'ResourceTable-batchButton', 'ResourceTable-bulkAction', `ResourceTable-bulk${key}`, action.className)}
        icon={action.icon}
        disabled={!count}
        loading={isActionRunning(this.list, action.key)}
        onclick={() => this.runAction(action, this.list.selectedModels())}
      >
        {actionLabel(action, count)}
      </Button>
    );
  }

  /** What the bulk actions run with. Default: one request per record, 3 at a time. */
  bulkRunner(): BulkRunner {
    return new ConcurrentBulkRunner();
  }

  bulkContext(): BulkActionContext<M> {
    return {
      list: this.list,
      runner: this.bulkRunner(),
      showResult: (summary: BulkSummary<M>, action: ResourceAction<M>) =>
        app.modal.show(() => import('./BulkResultModal'), { summary, definition: this.attrs.definition, action }),
      runAction: (action: ResourceAction<M>, models: M[]) => this.runAction(action, models),
    };
  }

  actionContext(): ResourceActionContext<M> {
    return { ...this.bulkContext(), edit: (model: M) => this.edit(model), delete: (model: M) => this.delete(model) };
  }

  /**
   * Run an action over `models`, after a confirmation when it needs one and applies to any of them.
   * Resolves to null when cancelled, without `models`, or when the action has no `run`.
   */
  runAction(action: ResourceAction<M>, models: M[]): Promise<BulkSummary<M> | null> {
    if (!models.length || !action.run) return Promise.resolve(null);

    const context = this.bulkContext();
    const { applicable, skipped } = partitionByAction(action, models);

    if (!applicable.length || !needsConfirmation(action)) {
      return executeAction(action, applicable, skipped, {}, context);
    }

    return new Promise((resolve) => {
      app.modal.show(() => import('./ResourceActionModal'), { definition: this.attrs.definition, action, models, context, ondone: resolve });
    });
  }

  /** Called once, since the bar holds the filter drafts. Override it to use a subclass. */
  filterBar(): ResourceFilterBar<M> {
    return new ResourceFilterBar<M>({ definition: this.attrs.definition, list: this.list, addToSearch: (filter) => this.addToSearch(filter) });
  }

  searchText(): string {
    return this.searchDraft.get('q', () => this.heldSearch ?? this.list.getQuery());
  }

  /**
   * Add a gambit to the search. A complete one (`is:suspended`) searches; a key (`group:`) waits in
   * the search box for its value.
   */
  addToSearch(filter: string): void {
    const current = this.searchText().trim();
    const q = current ? `${current} ${filter}` : filter;

    if (!filter.endsWith(':')) {
      this.heldSearch = null;
      this.searchDraft.set('q', q, (value) => this.list.setQuery(value));

      return;
    }

    this.searchDraft.discard();
    this.heldSearch = q;
    m.redraw.sync();

    const input = this.element?.querySelector<HTMLInputElement>(`#ResourceTable-search-${this.attrs.definition.type}`);

    input?.focus();
    input?.setSelectionRange(q.length, q.length);
  }

  viewItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (this.isSearchable()) {
      items.add('search', this.searchView(), 100);
    }

    return this.bar ? items.merge(this.bar.items()) : items;
  }

  actionItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const exporting = this.csv.running;

    if (exporting) {
      items.add(
        'export',
        <Button className="Button ResourceTable-exportProgress" icon="fas fa-times" onclick={() => this.csv.cancel()}>
          {exporting.total
            ? app.translator.trans('core.admin.resource.table.export_progress_total', { count: exporting.rows, total: exporting.total })
            : app.translator.trans('core.admin.resource.table.export_progress', { count: exporting.rows })}
        </Button>,
        110
      );
    }

    items.add(
      'refresh',
      <Button
        className="Button Button--icon ResourceTable-refresh"
        icon="fas fa-sync"
        title={app.translator.trans('core.admin.resource.table.refresh_button', {}, true)}
        aria-label={app.translator.trans('core.admin.resource.table.refresh_button', {}, true)}
        disabled={this.list.isLoading()}
        onclick={() => this.reload()}
      />,
      100
    );

    const settings = this.settingsItems();

    if (!settings.isEmpty()) items.add('settings', this.settingsView(settings), 90);

    items.merge(this.attrs.definition.toolbar(this.list));

    if (this.attrs.definition.canCreate()) {
      items.add(
        'create',
        <Button className="Button Button--primary ResourceTable-create" icon="fas fa-plus" onclick={() => this.create()}>
          {app.translator.trans('core.admin.resource.table.create_button')}
        </Button>,
        -100
      );
    }

    return items;
  }

  settingsView(items: ItemList<Mithril.Children>): Mithril.Children {
    return (
      <Dropdown
        className="ResourceTable-settings"
        buttonClassName="Button Button--icon ResourceTable-settingsToggle"
        menuClassName="Dropdown-menu--right"
        icon="fas fa-sliders-h"
        caretIcon=""
        label=""
        buttonAttrs={{ title: app.translator.trans('core.admin.resource.table.settings_label', {}, true) }}
        accessibleToggleLabel={app.translator.trans('core.admin.resource.table.settings_label', {}, true)}
        helperText={null}
      >
        {items.toArray()}
      </Dropdown>
    );
  }

  /** Flat menu items, because core styles only the direct items of a phone's menu sheet. */
  settingsItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const toggleable = ordered(this.columns()).filter(([, column]) => column.toggleable !== false);

    if (toggleable.length) {
      items.add('columnsSeparator', <Separator />, 51);
      items.add(
        'columnsHeader',
        Object.assign(<div className="ResourceTable-settingsHeading">{app.translator.trans('core.admin.resource.table.columns_heading')}</div>, {
          itemClassName: 'Dropdown-header',
        }),
        50
      );

      toggleable.forEach(([key, column], index) => {
        const visible = this.isColumnVisible(key, column);

        items.add(
          `column-${key}`,
          <label className="checkbox ResourceTable-columnToggle" onclick={(e: MouseEvent) => e.stopPropagation()}>
            <input
              type="checkbox"
              name={key}
              checked={visible}
              onchange={(e: Event) => this.toggleColumn(key, (e.target as HTMLInputElement).checked)}
            />
            {column.name}
          </label>,
          49 - index / 100
        );
      });
    }

    if (this.attrs.definition.canExport()) {
      items.add('exportSeparator', <Separator />, 11);
      items.add(
        'export',
        <Button className="ResourceTable-export" icon="fas fa-file-csv" disabled={!!this.csv.running} onclick={() => this.exportCsv()}>
          {app.translator.trans('core.admin.resource.table.export_button')}
        </Button>,
        10
      );
    }

    if (this.list.sorts().length) {
      items.add('sortSeparator', <Separator />, 1);
      items.add('sort', this.sortSelect(), 0);
    }

    return items;
  }

  exportCsv(): Promise<void> {
    return this.csv.start(this.visibleColumns());
  }

  /** Shown on phones only, where the sortable headers may be scrolled out of view. */
  sortSelect(): Mithril.Children {
    const options: Record<string, string> = { '': extractText(app.translator.trans('core.admin.resource.table.sort_default')) };

    this.list.sorts().forEach((sort) => {
      const label = extractText(this.sortLabel(sort));
      options[sort] = extractText(app.translator.trans('core.admin.resource.table.sort_ascending', { label }));
      options[`-${sort}`] = extractText(app.translator.trans('core.admin.resource.table.sort_descending', { label }));
    });

    const id = `ResourceTable-sort-${this.attrs.definition.type}`;

    return Object.assign(
      <div className="ResourceTable-sortSelect" onclick={(e: MouseEvent) => e.stopPropagation()}>
        <label className="ResourceTable-settingsHeading" for={id}>
          {app.translator.trans('core.admin.resource.table.sort_label')}
        </label>
        <Select
          id={id}
          className="FormControl"
          options={options}
          value={this.list.getSort()}
          onchange={(value: string) => this.list.setSort(value)}
        />
      </div>,
      { itemClassName: 'ResourceTable-sortItem' }
    );
  }

  isSearchable(): boolean {
    return !!this.attrs.definition.descriptor?.search;
  }

  searchView(): Mithril.Children {
    const type = this.attrs.definition.type;
    const id = `ResourceTable-search-${type}`;
    const value = this.searchText();
    const onchange = (text: string) => {
      this.heldSearch = null;
      this.searchDraft.set('q', text, (query) => this.list.setQuery(query));
    };

    const input = (
      <Input
        className="ResourceTable-searchInput"
        type="search"
        prefixIcon="fas fa-search"
        clearable={true}
        loading={this.searchDraft.has('q') || this.list.isLoading()}
        value={value}
        placeholder={app.translator.trans('core.admin.resource.table.search_placeholder', { label: this.attrs.definition.label(2) }, true)}
        ariaLabel={app.translator.trans('core.admin.resource.table.search_label', {}, true)}
        inputAttrs={{ className: 'ResourceTable-search', id }}
        onchange={onchange}
      />
    );

    return (
      <div className="ResourceTable-searchGroup">
        <label className="visually-hidden" for={id}>
          {app.translator.trans('core.admin.resource.table.search_label')}
        </label>
        {this.bar?.gambits().length ? (
          <GambitsAutocompleteDropdown resource={type} query={value} onchange={onchange}>
            {input}
          </GambitsAutocompleteDropdown>
        ) : (
          input
        )}
      </div>
    );
  }

  sortLabel(sort: string): Mithril.Children {
    const fields = this.fields!;

    if (fields.has(sort)) return fields.get(sort).label;

    const column = ordered(this.columns()).find(([, column]) => column.sort === sort);

    if (column) return column[1].name;

    return sort
      .replace(/([a-z])([A-Z])/g, '$1 $2')
      .replace(/[-_]+/g, ' ')
      .replace(/^./, (c) => c.toUpperCase());
  }

  columns(): ItemList<ColumnData<M>> {
    if (this.attrs.columns) return this.attrs.columns;

    const columns = new ItemList<ColumnData<M>>();

    Object.entries(this.fields!.toObject()).forEach(([key, item]) => {
      const field = item.content as Field<M>;

      if (!field.column) return;

      columns.add(
        key,
        { name: field.label, content: (model) => renderColumn(key, field, model), sort: field.column.sort, hidden: field.column.hidden },
        field.column.priority ?? item.priority
      );
    });

    columns.add(
      'actions',
      {
        name: <span className="visually-hidden">{app.translator.trans('core.admin.resource.table.actions_label')}</span>,
        content: (model) => this.rowActionsMenu(model),
        className: 'ResourceTable-actions',
        toggleable: false,
      },
      -100
    );

    return columns;
  }

  visibleColumns(): [string, ColumnData<M>][] {
    return ordered(this.columns()).filter(([key, column]) => this.isColumnVisible(key, column));
  }

  isColumnVisible(key: string, column: ColumnData<M>): boolean {
    if (column.toggleable === false) return true;

    return this.storedChoices().get(key) ?? !column.hidden;
  }

  /** Stores only what the user toggled, so the other columns keep following their `hidden` default. */
  toggleColumn(key: string, visible: boolean): void {
    const choices = new Map(this.storedChoices());

    choices.set(key, visible);

    this.columnChoices = choices;
    ColumnPreferences.save(this.attrs.definition.type, choices);
  }

  storedChoices(): Map<string, boolean> {
    return (this.columnChoices ??= ColumnPreferences.load(this.attrs.definition.type));
  }

  /** Extra classes for `.ResourceTable-container`. */
  containerClassName(): string {
    return '';
  }

  tableView(): Mithril.Children {
    const columns = this.visibleColumns();
    const models = this.list.getItems();
    const loading = this.list.isLoading();
    const loaded = this.list.getPages().length > 0;
    const selectable = this.bulkActions().length > 0;

    return (
      <div
        className={classList('ResourceTable-container', loading && 'ResourceTable-container--loading', this.containerClassName())}
        aria-busy={loading ? 'true' : 'false'}
        oncreate={(vnode: Mithril.VnodeDOM) => (this.unfloatMenus = floatMenus(vnode.dom as HTMLElement))}
        onremove={() => this.unfloatMenus?.()}
      >
        <table className="ResourceTable-table">
          <caption className="visually-hidden">{this.attrs.definition.label(2)}</caption>
          <thead>
            <tr>
              {selectable && this.selectAllView()}
              {columns.map(([key, column]) => this.headerView(key, column))}
            </tr>
          </thead>
          <tbody>
            {models.length
              ? models.map((model) => this.rowView(model, columns, selectable))
              : loaded && this.emptyView(columns.length + (selectable ? 1 : 0))}
          </tbody>
        </table>
        {loading && <LoadingIndicator size="large" />}
      </div>
    );
  }

  selectAllView(): Mithril.Children {
    const selectable = (model: M) => this.isSelectable(model);
    const any = this.list.getItems().some(selectable);
    const all = this.list.isPageSelected(selectable);

    return (
      <th scope="col" className="ResourceTable-selectHeader">
        <input
          type="checkbox"
          className="ResourceTable-selectAll"
          aria-label={app.translator.trans('core.admin.resource.table.select_all_label', {}, true)}
          checked={all}
          indeterminate={!all && this.list.selectedModels().length > 0}
          disabled={!any}
          onchange={(e: Event) => this.list.setPageSelected((e.target as HTMLInputElement).checked, selectable)}
        />
      </th>
    );
  }

  selectView(model: M): Mithril.Children {
    const id = model.id()!;
    const name = this.attrs.definition.recordLabel(model);
    const enabled = this.isSelectable(model);

    return (
      <td className="ResourceTable-selectCell">
        <input
          type="checkbox"
          className="ResourceTable-select"
          aria-label={app.translator.trans('core.admin.resource.table.select_label', { name }, true)}
          title={enabled ? undefined : app.translator.trans('core.admin.resource.table.not_selectable', { name }, true)}
          checked={enabled && this.list.isSelected(id)}
          disabled={!enabled}
          onchange={(e: Event) => this.list.setSelected(id, (e.target as HTMLInputElement).checked)}
        />
      </td>
    );
  }

  headerView(key: string, column: ColumnData<M>): Mithril.Children {
    const sort = column.sort;

    if (!sort || !this.list.isSortable(sort)) {
      return (
        <th scope="col" data-column-name={key} className={column.className}>
          {column.name}
        </th>
      );
    }

    const current = this.list.getSort();
    const direction = current === sort ? 'ascending' : current === `-${sort}` ? 'descending' : 'none';
    const icon = { ascending: 'fas fa-arrow-up', descending: 'fas fa-arrow-down', none: 'fas fa-arrows-alt-v' }[direction];

    return (
      <th
        scope="col"
        data-column-name={key}
        aria-sort={direction}
        className={classList(column.className, 'ResourceTable-sortable', direction !== 'none' && 'is-sorted')}
      >
        <button type="button" className="ResourceTable-sort" onclick={() => this.toggleSort(sort)}>
          {column.name}
          <Icon name={icon} className="ResourceTable-sortIcon" />
        </button>
      </th>
    );
  }

  toggleSort(sort: string): Promise<void> {
    const current = this.list.getSort();
    const next = current === sort ? `-${sort}` : current === `-${sort}` ? '' : sort;

    return this.list.setSort(next);
  }

  /** Extra attributes for one record's `<tr>`; a `className` joins the row's own. */
  rowAttrs(_model: M): Record<string, unknown> {
    return {};
  }

  rowView(model: M, columns: [string, ColumnData<M>][], selectable: boolean = false): Mithril.Children {
    const selected = selectable && this.list.isSelected(model.id()!);
    const { className, ...attrs } = this.rowAttrs(model);

    return (
      <tr {...attrs} key={model.id()} data-id={model.id()} className={classList('ResourceTable-row', selected && 'is-selected', className as string)}>
        {selectable && this.selectView(model)}
        {columns.map(([key, column]) => (
          <td data-column-name={key} className={column.className} {...(column.attrs?.(model) ?? {})}>
            {column.content(model)}
          </td>
        ))}
      </tr>
    );
  }

  /**
   * The items of a record's actions menu: `edit`, the others by priority, then a separator and the
   * destructive ones. An item added at an ordinary priority lands before the separator.
   */
  rowActionItems(model: M): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    Object.entries(this.currentResourceActions().toObject()).forEach(([key, item]) => {
      const action = item.content as ResourceAction<M>;

      if (!isRowAction(action) || (action.applies && !action.applies(model))) return;

      const priority = action.destructive ? DESTRUCTIVE_BAND + item.priority / 1000 : key === 'edit' ? 1000 + item.priority : item.priority;

      items.add(key, this.rowActionButton(action, model), priority);
    });

    // listItems() drops a separator that ends up first or last.
    items.add('destructiveSeparator', <Separator />, DESTRUCTIVE_BAND / 2);

    return items;
  }

  rowActionsMenu(model: M, items: ItemList<Mithril.Children> = this.rowActionItems(model)): Mithril.Children {
    const entries = items.toArray().filter((item) => !(item && typeof item === 'object' && 'tag' in item && item.tag === Separator));

    if (!entries.length) return null;

    return (
      <Dropdown
        className="ResourceTable-rowMenu"
        buttonClassName="Button Button--icon Button--flat ResourceTable-rowMenuToggle"
        menuClassName="Dropdown-menu--right"
        icon="fas fa-ellipsis-h"
        caretIcon=""
        label=""
        accessibleToggleLabel={app.translator.trans(
          'core.admin.resource.table.row_actions_label',
          { name: this.attrs.definition.recordLabel(model) },
          true
        )}
        helperText={null}
      >
        {items.toArray()}
      </Dropdown>
    );
  }

  triggerAction(action: ResourceAction<M>, model: M): void {
    if (action.open) action.open(model, this.actionContext());
    else this.runAction(action, [model]);
  }

  rowActionButton(action: ResourceAction<M>, model: M): Mithril.Children {
    return (
      <Button
        className={classList(`ResourceTable-${action.key}`, action.destructive && 'ResourceTable-menuAction--danger', action.className)}
        icon={action.icon ?? 'fas fa-bolt'}
        loading={isActionRunning(this.list, action.key, model)}
        onclick={() => this.triggerAction(action, model)}
      >
        {actionLabel(action, 1)}
      </Button>
    );
  }

  isFiltered(): boolean {
    const params = this.list.getParams();

    return !!params.q || !!Object.keys(params.filter ?? {}).length;
  }

  emptyView(colspan: number): Mithril.Children {
    const filtered = this.isFiltered();

    return (
      <tr className="ResourceTable-emptyRow">
        <td colSpan={colspan} className="ResourceTable-empty">
          <div className="ResourceTable-emptyState">
            <Icon name={filtered ? 'fas fa-search' : 'far fa-folder-open'} className="ResourceTable-emptyIcon" />
            <h3 className="ResourceTable-emptyTitle">
              {filtered
                ? app.translator.trans('core.admin.resource.table.no_results_title')
                : app.translator.trans('core.admin.resource.table.empty_title')}
            </h3>
            <p className="ResourceTable-emptyDescription">
              {filtered
                ? app.translator.trans('core.admin.resource.table.no_results_description')
                : app.translator.trans('core.admin.resource.table.empty_description', { label: this.attrs.definition.label(2) })}
            </p>
            {filtered ? (
              <Button className="Button ResourceTable-emptyClear" onclick={() => this.clearSearchAndFilters()}>
                {app.translator.trans('core.admin.resource.table.clear_filters_button')}
              </Button>
            ) : (
              this.attrs.definition.canCreate() && (
                <Button className="Button Button--primary ResourceTable-emptyCreate" icon="fas fa-plus" onclick={() => this.create()}>
                  {app.translator.trans('core.admin.resource.table.create_button')}
                </Button>
              )
            )}
          </div>
        </td>
      </tr>
    );
  }

  /** Required filters stay set. */
  clearSearchAndFilters(): Promise<void> {
    this.searchDraft.discard();
    this.heldSearch = null;
    this.bar?.drafts.discard();

    const q = this.list.getQuery();

    return this.list
      .clearFilters()
      .then(() => (q ? this.list.setQuery('') : undefined))
      .catch(() => {});
  }

  paginationView(): Mithril.Children {
    const list = this.list;
    const page = list.currentPage();
    const pages = list.pageCount();

    if (pages !== null) {
      return pages > 1 ? (
        <div className="ResourceTable-pagination">
          <Pagination total={list.totalItems!} perPage={list.pageSize!} currentPage={page} onChange={(p: number) => list.goto(p)} />
        </div>
      ) : null;
    }

    if (!list.hasPrev() && !list.hasNext() && page <= 1) return null;

    return (
      <nav
        className="ResourceTable-pagination ResourceTable-prevNext"
        aria-label={app.translator.trans('core.admin.resource.table.pagination_label', {}, true)}
      >
        <Button
          className="Button ResourceTable-prev"
          icon="fas fa-chevron-left"
          disabled={page <= 1 || list.isLoading()}
          onclick={() => list.goto(page - 1)}
        >
          {app.translator.trans('core.admin.resource.table.previous_button')}
        </Button>
        <span className="ResourceTable-page">{app.translator.trans('core.admin.resource.table.page', { page })}</span>
        <Button className="Button ResourceTable-next" disabled={!list.hasNext() || list.isLoading()} onclick={() => list.goto(page + 1)}>
          {app.translator.trans('core.admin.resource.table.next_button')}
          <Icon name="fas fa-chevron-right" className="Button-icon ResourceTable-nextIcon" />
        </Button>
      </nav>
    );
  }

  reload(): Promise<void> {
    return this.list.goto(this.list.currentPage());
  }

  create(): void {
    app.modal.show(() => import('./ResourceFormModal'), { definition: this.attrs.definition, model: null, onsaved: () => this.reload() });
  }

  edit(model: M): void {
    app.modal.show(() => import('./ResourceFormModal'), { definition: this.attrs.definition, model, onsaved: () => this.reload() });
  }

  /** The modal that confirms and deletes one record. `delete()` adds the list reload to its `ondeleted`. */
  deleteModal(model: M): { modal: ModalClass; attrs: Pick<ResourceDeleteModalAttrs<M>, 'definition' | 'model' | 'ondeleted'> } {
    return { modal: () => import('./ResourceDeleteModal'), attrs: { definition: this.attrs.definition, model } };
  }

  delete(model: M): void {
    const { modal, attrs } = this.deleteModal(model);

    app.modal.show(modal, {
      ...attrs,
      ondeleted: (deleted: M) => {
        attrs.ondeleted?.(deleted);
        this.list.gotoAfterRemoval();
      },
    });
  }
}
