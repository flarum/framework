import app from '../../app';
import Button from '../../../common/components/Button';
import Dropdown from '../../../common/components/Dropdown';
import LoadingIndicator from '../../../common/components/LoadingIndicator';
import Separator from '../../../common/components/Separator';
import { GambitType } from '../../../common/query/IGambit';
import type IGambit from '../../../common/query/IGambit';
import type Model from '../../../common/Model';
import ItemList from '../../../common/utils/ItemList';
import classList from '../../../common/utils/classList';
import extractText from '../../../common/utils/extractText';
import type Stream from '../../../common/utils/Stream';
import { rangeLabel, relatedModel, TEXT_FILTER_TYPES } from '../../../common/resource/inputs/filterValues';
import RelationInput from '../../../common/resource/inputs/RelationInput';
import RelationOptions from '../../../common/resource/inputs/RelationOptions';
import type InputFactory from '../../../common/resource/inputs/InputFactory';
import { relatedRecordLabel, splitList } from '../../../common/resource/resolvers';
import type ResourceDefinition from '../../../common/resource/ResourceDefinition';
import type ResourceListState from '../../../common/resource/ResourceListState';
import type { Filter } from '../../../common/resource/types';
import type Mithril from 'mithril';
import Drafts from './Drafts';
import FilterChips from './FilterChips';
import ordered from './ordered';

export interface ResourceFilterBarAttrs<M extends Model = Model> {
  definition: ResourceDefinition<M>;
  list: ResourceListState<M>;
  /** Adds a gambit (`is:suspended`, `group:`) to the search. Without it, the panel shows no search filters. */
  addToSearch?: (filter: string) => void;
}

/** A gambit offered in the panel; `hint` describes the value a key (`group:`) still needs. */
export interface SearchFilterChip {
  filter: string;
  hint?: string;
}

const anyLabel = () => app.translator.trans('core.lib.resource.filter.any', {}, true);

/**
 * The filters of a `ResourceTable`: the "Filter" button with its panel, and the chips of the filters
 * that are set.
 */
export default class ResourceFilterBar<M extends Model = Model> {
  readonly definition: ResourceDefinition<M>;
  readonly list: ResourceListState<M>;
  readonly inputs: InputFactory;
  /** Text typed into filter inputs, by filter key, until its request has settled. */
  readonly drafts = new Drafts();

  protected relations: Record<string, RelationOptions> = {};

  constructor(readonly attrs: ResourceFilterBarAttrs<M>) {
    this.definition = attrs.definition;
    this.list = attrs.list;
    this.inputs = attrs.definition.filterInputs();
  }

  get filters(): ItemList<Filter> {
    return this.list.filters();
  }

  destroy(): void {
    this.drafts.discard();
    Object.values(this.relations).forEach((options) => options.cancel());
  }

  items(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const filters = this.toolbarFilters();

    if (filters.length || this.searchFilterChips().length) items.add('filters', this.panelView(filters), 80);

    return items;
  }

  chips(): Mithril.Children {
    return this.activeCount() ? <FilterChips bar={this} /> : null;
  }

  activeCount(): number {
    return ordered(this.filters).filter(([key]) => this.list.getFilter(key) !== '').length;
  }

  gambits(): IGambit[] {
    if (!this.definition.descriptor?.search) return [];

    return app.search.gambits.for(this.definition.type).filter((gambit) => gambit.enabled());
  }

  /** One chip per value of a grouped gambit (`is:suspended`), the bare key of any other (`group:`). */
  searchFilterChips(): SearchFilterChip[] {
    if (!this.attrs.addToSearch) return [];

    return this.gambits().flatMap((gambit): SearchFilterChip[] => {
      if (gambit.type === GambitType.Grouped) {
        const { group, key } = (gambit as IGambit<GambitType.Grouped>).suggestion();

        return (key instanceof Array ? key : [key]).map((value) => ({ filter: `${group}:${value}` }));
      }

      const { key, hint } = (gambit as IGambit<GambitType.KeyValue>).suggestion();

      return [{ filter: `${key}:`, hint }];
    });
  }

  searchFilterItems(): Mithril.Children[] {
    const chips = this.searchFilterChips();

    if (!chips.length) return [];

    const heading = (
      <div className="ResourceTable-filterGroupLabel" onclick={(e: MouseEvent) => e.stopPropagation()}>
        {app.translator.trans('core.admin.resource.table.search_filters_heading')}
      </div>
    );

    return [
      Object.assign(heading, { itemClassName: classList('Dropdown-header', 'ResourceTable-filterGroup', 'ResourceTable-filterGroup--search') }),
      this.inGroup(
        <div className="ResourceTable-searchFilters">
          {chips.map(({ filter, hint }) => (
            <Button className="Button ResourceTable-searchFilter" data-filter={filter} onclick={() => this.attrs.addToSearch!(filter)}>
              <code>{filter}</code>
              {!!hint && <span className="ResourceTable-searchFilterHint">{hint}</span>}
            </Button>
          ))}
        </div>,
        'search'
      ),
    ];
  }

  /** Leaves out a filter that a gambit covers in the search box, unless its `hideWhenSearchable` is false. */
  toolbarFilters(): [string, Filter][] {
    const gambitKeys = new Set(this.gambits().map((gambit) => gambit.filterKey()));

    return ordered(this.filters).filter(([key, filter]) => !(gambitKeys.has(key) && filter.hideWhenSearchable !== false));
  }

  /**
   * Flat menu items, because core styles only the direct items of a phone's menu sheet. Add items through
   * `menuItems()`, `relationMenuItems()` or `searchFilterItems()`; one added to the `Dropdown`'s children
   * needs a `key` of its own, as they all have one.
   */
  panelView(filters: [string, Filter][]): Mithril.Children {
    const count = filters.filter(([key]) => this.list.getFilter(key) !== '').length;
    const items: Mithril.Children[] = [];

    filters.forEach(([key, filter], index) => {
      const heading = (
        <div className="ResourceTable-filterGroupLabel" onclick={(e: MouseEvent) => e.stopPropagation()}>
          {filter.label}
        </div>
      );

      Object.assign(heading, { itemClassName: classList('Dropdown-header', 'ResourceTable-filterGroup', `ResourceTable-filterGroup--${key}`) });

      items.push(
        ...this.withKeys(`filter-${key}`, [
          index > 0 && <Separator />,
          heading,
          ...this.menuItems(key, filter).map((item) => this.inGroup(item, key)),
        ])
      );
    });

    const searchFilters = this.searchFilterItems();

    items.push(...this.withKeys('search', [searchFilters.length > 0 && items.length > 0 && <Separator />, ...searchFilters]));

    return (
      <Dropdown
        className="ResourceTable-filterPanel"
        buttonClassName={classList('Button', count && 'is-active')}
        icon="fas fa-filter"
        label={
          // CSS draws the count, which keeps it out of the label's text, from which Dropdown builds the accessible name.
          <span className="ResourceTable-filterButtonLabel" data-count={count > 0 ? count : undefined}>
            {app.translator.trans('core.admin.resource.table.filter_button')}
          </span>
        }
        accessibleToggleLabel={app.translator.trans('core.admin.resource.table.filter_toggle_label', { count }, true)}
        helperText={null}
        onshow={() => filters.forEach(([key, filter]) => this.loadRelation(key, filter))}
        onupdate={this.keepFocusInMenu(filters)}
      >
        {items}
      </Dropdown>
    );
  }

  /**
   * Called before a redraw of the menu, returns what to run after it. The focus stays in its filter when the redraw removes the
   * focused control, and a control that the redraw pushes out of view comes back; one that the admin has scrolled away stays there.
   */
  protected keepFocusInMenu(filters: [string, Filter][]): (vnode: Mithril.VnodeDOM) => void {
    const focused = document.activeElement;
    const focusedItem = focused?.closest('.ResourceTable-filterGroupItem');
    const focusedFilter = filters.find(([key]) => focusedItem?.classList.contains(`ResourceTable-filterGroupItem--${key}`));

    const menu = focused?.closest('.ResourceTable-filterPanel > .Dropdown-menu');
    const position = () => {
      const control = focused!.getBoundingClientRect();
      const box = menu!.getBoundingClientRect();

      return { top: control.top - box.top, visible: control.bottom > box.top && control.top < box.bottom };
    };
    // The first record that a pressed "Load more" brings takes the button's place, and the focus with it.
    const before = menu && !focused!.matches('.ResourceTable-filterMore.disabled') ? position() : null;

    return ({ dom }) => {
      // An unpicked record that is not among the loaded ones is gone, for example.
      if (focusedFilter && !focused!.isConnected) this.filterControls(dom, focusedFilter[0]).pop()?.focus();
      else if (before?.visible && position().top !== before.top) focused!.scrollIntoView({ block: 'nearest' });
    };
  }

  inGroup(item: Mithril.Children, key: string): Mithril.Children {
    if (item && typeof item === 'object' && 'tag' in item) {
      const vnode = item as Mithril.Vnode<{ itemClassName?: string }> & { itemClassName?: string };
      const groupClass = classList('ResourceTable-filterGroupItem', `ResourceTable-filterGroupItem--${key}`);

      // listItems() reads `attrs.itemClassName` first.
      if (vnode.attrs?.itemClassName) vnode.attrs.itemClassName = classList(vnode.attrs.itemClassName, groupClass);
      else vnode.itemClassName = groupClass;
    }

    return item;
  }

  /**
   * Keeps a redraw from reusing an item, and the focus in it, for another one when a list above it changes.
   * An item is told apart by its own key, its name in an `ItemList` or its `data-value`, any other, also a `false` or `null` slot, by its place among those without any of them.
   */
  protected withKeys(group: string, items: Mithril.Children[]): Mithril.Children[] {
    const counts: Record<string, number> = {};

    return items.map((item) => {
      const {
        key: ownKey,
        tag,
        attrs,
        itemName,
        itemClassName,
      } = (item || {}) as Mithril.Vnode<Mithril.Attributes> & { tag: any; itemName?: string; itemClassName?: string };
      const name = ownKey ?? itemName ?? attrs?.['data-value'];
      const id = name === undefined ? group : `${group}=${name}`;
      const key = `${id} ${(counts[id] = (counts[id] ?? 0) + 1)}`;

      if (!item) return item;

      // listItems() renders an `isListItem` component, such as a separator, as it is, any other item in an `<li>` with the key, name and classes of the fragment.
      if (tag?.isListItem) return { ...(item as Mithril.Vnode), attrs: { ...attrs, key } };

      return Object.assign(
        m.fragment({ key, itemClassName: classList(attrs?.itemClassName || itemClassName, tag?.isActive?.(attrs) && 'active') }, [item]),
        { itemName }
      );
    });
  }

  setFilter(key: string, value: string): Promise<void> {
    return this.list.setFilter(key, value);
  }

  clear(): Promise<void> {
    this.drafts.discard();

    return this.list.clearFilters().catch(() => {});
  }

  /** The `[value, label]` choices of a yes/no or enum filter, null for any other. */
  choices(filter: Filter): [string, Mithril.Children][] | null {
    if (typeof filter.input === 'function') return null;

    const any: [string, Mithril.Children][] = filter.required ? [] : [['', anyLabel()]];

    if (filter.input.type === 'tri-state') {
      return [
        ...any,
        ['1', app.translator.trans('core.lib.resource.filter.yes', {}, true)],
        ['0', app.translator.trans('core.lib.resource.filter.no', {}, true)],
      ];
    }

    if (filter.input.type === 'enum') {
      return [...any, ...(filter.input.choices as [string, string][])];
    }

    return null;
  }

  /** Whether the value is a comma-separated list. */
  isMultiple(filter: Filter): boolean {
    return typeof filter.input !== 'function' && !!filter.input.multiple;
  }

  values(filter: Filter, value: string): string[] {
    if (value === '') return [];

    return this.isMultiple(filter) ? splitList(value) : [value];
  }

  /** The filter's value once `value` is picked: a multiple filter toggles it in its list (`''` clears it). */
  picked(filter: Filter, current: string, value: string): string {
    if (!this.isMultiple(filter) || value === '') return value;

    const values = this.values(filter, current);

    return (values.includes(value) ? values.filter((v) => v !== value) : [...values, value]).join(',');
  }

  /** The value without one item of a multiple filter, `''` for any other. */
  without(filter: Filter, current: string, value: string): string {
    return this.isMultiple(filter)
      ? this.values(filter, current)
          .filter((v) => v !== value)
          .join(',')
      : '';
  }

  menuItems(key: string, filter: Filter): Mithril.Children[] {
    const choices = this.choices(filter);
    const current = this.list.getFilter(key);
    const values = this.values(filter, current);

    if (choices) {
      return choices.map(([value, label]) => this.choice(key, value, label, value === '' ? current === '' : values.includes(value)));
    }

    const relation = this.relationSpec(filter);

    if (relation) return this.relationMenuItems(key, relation);

    return [
      <div className="ResourceTable-filterControl" onclick={(e: MouseEvent) => e.stopPropagation()}>
        {this.control(key, filter)}
      </div>,
    ];
  }

  choice(key: string, value: string, label: Mithril.Children, active: boolean): Mithril.Children {
    const filter = this.filters.has(key) ? this.filters.get(key) : null;
    const multiple = !!filter && this.isMultiple(filter);

    return (
      <Button
        icon={active ? 'fas fa-check' : true}
        active={active}
        itemClassName={active ? 'active' : undefined}
        aria-pressed={active ? 'true' : 'false'}
        data-value={value}
        onclick={(e: MouseEvent) => {
          if (multiple && value !== '') e.stopPropagation();

          this.setFilter(key, filter ? this.picked(filter, this.list.getFilter(key), value) : value);
        }}
      >
        {label}
      </Button>
    );
  }

  relationSpec(filter: Filter): { related: string; display?: string } | null {
    if (typeof filter.input === 'function' || filter.input.type !== 'relation' || !filter.input.related) return null;

    return { related: filter.input.related, display: filter.input.display };
  }

  relationOptions(key: string, related: string): RelationOptions {
    return (this.relations[key] ??= new RelationOptions(related));
  }

  loadRelation(key: string, filter: Filter): void {
    const relation = this.relationSpec(filter);

    if (relation) this.relationOptions(key, relation.related).ensureLoaded();
  }

  relationMenuItems(key: string, spec: { related: string; display?: string }): Mithril.Children[] {
    const options = this.relationOptions(key, spec.related);
    const current = this.list.getFilter(key);
    const filter = this.filters.has(key) ? this.filters.get(key) : null;
    const currentIds = filter ? this.values(filter, current) : current ? [current] : [];
    const label = (model: Model) => relatedRecordLabel(model, spec.display);
    const items: Mithril.Children[] = [];

    if (options.searchable()) {
      items.push(
        <div className="ResourceTable-filterSearch" onclick={(e: MouseEvent) => e.stopPropagation()}>
          <input
            className="FormControl"
            type="search"
            value={options.query}
            placeholder={app.translator.trans('core.lib.search.placeholder', {}, true)}
            aria-label={app.translator.trans('core.lib.search.placeholder', {}, true)}
            oninput={(e: InputEvent) => options.search((e.target as HTMLInputElement).value)}
            onkeydown={(e: KeyboardEvent) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                options.loadItems();
              }
            }}
          />
        </div>
      );
    }

    if (!filter?.required) items.push(this.choice(key, '', anyLabel(), current === ''));

    const exclude = filter?.exclude;
    const records = options.items.filter((model) => !currentIds.includes(model.id()!) && !exclude?.(model));

    currentIds.forEach((id) => {
      const selected = relatedModel(spec.related, id);

      if (selected) items.push(this.choice(key, id, label(selected), true));
    });

    records.forEach((model) => items.push(this.choice(key, model.id()!, label(model), false)));

    if (options.failed) {
      items.push(
        <div className="ResourceTable-filterError" role="alert" onclick={(e: MouseEvent) => e.stopPropagation()}>
          <span>{app.translator.trans('core.lib.resource.relation.load_error')}</span>
          <Button
            className="Button Button--link ResourceTable-filterRetry"
            loading={options.isLoading}
            onclick={(e: MouseEvent) => {
              e.stopPropagation();
              this.loadFromButton(e, key, options, options.retry());
            }}
          >
            {app.translator.trans('core.lib.resource.relation.retry_button')}
          </Button>
        </div>
      );
    } else if (options.hasMore) {
      items.push(
        <Button
          className={classList('ResourceTable-filterMore', { disabled: options.isLoading })}
          icon={options.isLoading ? <LoadingIndicator containerClassName="Button-icon" display="inline" size="small" /> : 'fas fa-angle-down'}
          onclick={(e: MouseEvent) => {
            // Button's `loading` drops `onclick`, and a second press would then close the menu.
            e.stopPropagation();
            if (!options.isLoading) this.loadFromButton(e, key, options, options.loadMore());
          }}
        >
          {app.translator.trans('core.lib.resource.relation.load_more')}
        </Button>
      );
    } else if (options.isLoading) {
      items.push(<LoadingIndicator display="block" size="small" />);
    }

    return items;
  }

  /** The controls among a filter's items in `menu`; every control in `menu` when no item is marked as the filter's, as outside `panelView()`. */
  protected filterControls(menu: Element, key: string): HTMLElement[] {
    const items = Array.from(menu.getElementsByClassName(`ResourceTable-filterGroupItem--${key}`));

    return (items.length ? items : [menu]).flatMap((item) => Array.from(item.querySelectorAll<HTMLElement>('input, button')));
  }

  /** Moves the keyboard focus from the pressed button to the first record the load brought, or to the filter's last control if the button is gone. */
  protected async loadFromButton(event: MouseEvent, key: string, options: RelationOptions, load: Promise<void>): Promise<void> {
    const button = event.currentTarget as HTMLElement;
    const menu = button.closest('.Dropdown-menu') ?? (button.closest('.ResourceTable-filterError') ?? button).parentElement!;
    const known = options.loaded ? options.items.length : 0;
    const brought = () => {
      const ids = options.items.slice(known).map((model) => model.id());

      return this.filterControls(menu, key).find((control) => ids.includes(control.dataset.value));
    };

    await RelationInput.keepFocus(button, load, () => brought() ?? this.filterControls(menu, key).pop());

    // "Load more" is still there when more records follow.
    if (document.activeElement === button && !options.failed) brought()?.focus();
  }

  control(key: string, filter: Filter): Mithril.Children {
    const stream = this.stream(key, filter);

    return typeof filter.input === 'function'
      ? filter.input({ stream })
      : this.inputs.render(filter.input, { name: key, stream, label: filter.label });
  }

  valueLabel(key: string, filter: Filter, value: string): Mithril.Children {
    if (this.isMultiple(filter)) {
      return this.values(filter, value)
        .map((item) => extractText(this.itemLabel(key, filter, item)))
        .join(', ');
    }

    return this.itemLabel(key, filter, value);
  }

  itemLabel(key: string, filter: Filter, value: string): Mithril.Children {
    const choice = this.choices(filter)?.find(([choiceValue]) => choiceValue === value);

    if (choice) return choice[1];

    const relation = this.relationSpec(filter);

    if (relation) {
      const model = relatedModel(relation.related, value);

      return model ? relatedRecordLabel(model, relation.display) : value;
    }

    if (typeof filter.input !== 'function' && filter.input.type === 'range') return rangeLabel(value);

    return value;
  }

  stream(key: string, filter: Filter): Stream<string> {
    const debounced = typeof filter.input !== 'function' && (filter.input.debounce ?? TEXT_FILTER_TYPES.includes(filter.input.type));

    const stream = (...args: [string] | []) => {
      if (args.length) {
        const value = args[0] ?? '';

        if (debounced) this.drafts.set(key, value, (v) => this.setFilter(key, v));
        else this.setFilter(key, value);

        return value;
      }

      return debounced ? this.drafts.get(key, () => this.list.getFilter(key)) : this.list.getFilter(key);
    };

    return stream as unknown as Stream<string>;
  }

  /**
   * The filter keys the gambits in the search add, with a `-` when negated. `Store.find()` lets them
   * replace a set filter of the same key, unless the gambit has `predicates` and an array value.
   */
  searchFilterKeys(): Set<string> {
    const keys = new Set<string>();
    const q = this.list.getQuery();

    if (q && this.gambits().length) {
      app.search.gambits.match(this.definition.type, q, (gambit, matches, negate) => {
        Object.keys(gambit.toFilter(matches, negate)).forEach((key) => keys.add(key));
      });
    }

    return keys;
  }

  /**
   * `overridden` when the search sends the same filter, `conflict` when it sends the opposite one
   * (`-suspended` against `suspended`), else null.
   */
  searchRelation(key: string, value: string, searchKeys: Set<string> = this.searchFilterKeys()): 'overridden' | 'conflict' | null {
    const [sent] = this.list.filterParam(key, value);

    if (searchKeys.has(sent)) return 'overridden';

    const opposite = sent.startsWith('-') ? sent.slice(1) : `-${sent}`;

    return searchKeys.has(opposite) ? 'conflict' : null;
  }
}
