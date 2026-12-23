import type Mithril from 'mithril';
import type Model from '../Model';
import ItemList from '../utils/ItemList';
import { ucfirst } from '../utils/string';
import { deleteAction, editAction, type ResourceAction } from './actions';
import { loadDescriptor } from './descriptor';
import recordLabel from './recordLabel';
import { fieldsFromDescriptor } from './fieldsFromDescriptor';
import type * as ResourceInputs from './inputs';
import type InputFactory from './inputs/InputFactory';
import { defaultFilterResolvers, defaultInputResolvers, resolveFilterInput, resolveInput } from './resolvers';
import type ResourceListState from './ResourceListState';
import type { Field, FieldDescriptor, Filter, FilterDescriptor, FilterResolver, InputResolver, ResourceDescriptor } from './types';

function humanize(value: string): string {
  const words = value
    .replace(/([a-z])([A-Z])/g, '$1 $2')
    .replace(/[-_]+/g, ' ')
    .toLowerCase();

  return ucfirst(words);
}

/**
 * Everything a view needs to know about a resource type. `new ResourceDefinition('users')` is a full
 * definition whose fields, sorts and filters are inferred from the server's descriptor; subclasses
 * (and `extend()`) override by key.
 */
export default class ResourceDefinition<M extends Model = Model> {
  /** Null until `load()` resolves. */
  descriptor: ResourceDescriptor | null = null;

  /** The inputs chunk (`./inputs`), set together with `descriptor`. */
  protected inputs: typeof ResourceInputs | null = null;

  constructor(readonly type: string) {}

  /**
   * Fetch the descriptor (memoized per session) and the inputs chunk. Views await this before
   * rendering; `fields()`, `formInputs()` and `filterInputs()` need it. Rejects when one of the two
   * fails, leaving the definition as it was; calling it again retries.
   *
   * A subclass that needs more, such as a module with its own `RelationInput` subclass, loads it
   * after `await super.load()`: that module can only import from the inputs chunk once it is there.
   */
  async load(): Promise<this> {
    const [descriptor, inputs] = await Promise.all([loadDescriptor(this.type), import('./inputs')]);

    this.descriptor = descriptor;
    this.inputs = inputs;

    return this;
  }

  /**
   * Maps described fields to inputs, see `defaultInputResolvers()`. Add a keyed resolver with a
   * higher priority to handle your fields; `fieldInput()` consults the list. A fresh list on every
   * call, so `extend()`-ing it never mutates another definition's; `fields()` builds it once per
   * pass and hands it to `fieldInput()`.
   */
  inputResolvers(): ItemList<InputResolver> {
    return defaultInputResolvers();
  }

  /**
   * A described field's input and the value/serialize/column overrides that go with it, null for
   * none: the first matching `resolvers` entry (`fields()` passes its one `inputResolvers()` build;
   * omitted, the list is built for this call). Override it to decide one field outright and return
   * `super.fieldInput(descriptor, resolvers)` for the rest.
   */
  fieldInput(descriptor: FieldDescriptor, resolvers: ItemList<InputResolver> = this.inputResolvers()): Partial<Field<M>> | null {
    return resolveInput(descriptor, resolvers);
  }

  /**
   * The input factory this resource's forms render with. Register a type here to add or replace an
   * input in every form of the resource, or `extend()` this at boot to do so for every resource;
   * `ResourceForm`'s `inputs` attr replaces it for one form. Throws before `load()`.
   */
  formInputs(): InputFactory {
    const { InputFactory, defaultFormInputs } = this.loadedInputs('formInputs');

    return new InputFactory(defaultFormInputs());
  }

  /**
   * The input factory the filter bar renders with: the default filter inputs plus `range`.
   * Extended like `formInputs()`. Throws before `load()`.
   */
  filterInputs(): InputFactory {
    const { InputFactory, bareFilterInput, defaultFilterInputs, rangeFilterInput } = this.loadedInputs('filterInputs');

    return new InputFactory(defaultFilterInputs(), bareFilterInput).register('range', rangeFilterInput);
  }

  /** The inputs chunk, for the method `caller`, which the error before `load()` names. */
  protected loadedInputs(caller: string): typeof ResourceInputs {
    if (!this.inputs) {
      throw new Error(`ResourceDefinition(${this.type}): call load() before ${caller}().`);
    }

    return this.inputs;
  }

  /**
   * The keyed field registry built from the descriptor, each input from `fieldInput()` with one
   * `inputResolvers()` build shared by all fields.
   */
  fields(): ItemList<Field<M>> {
    if (!this.descriptor) {
      throw new Error(`ResourceDefinition(${this.type}): call load() before fields().`);
    }

    const resolvers = this.inputResolvers();

    return fieldsFromDescriptor<M>(this.descriptor, (descriptor) => this.fieldInput(descriptor, resolvers));
  }

  /**
   * Maps described filters to input specs, see `defaultFilterResolvers()`. A fresh list on every
   * call, so `extend()`-ing it never mutates another definition's; `filters()` builds it once per
   * pass and hands it to `filterInput()`.
   */
  filterResolvers(): ItemList<FilterResolver> {
    return defaultFilterResolvers();
  }

  /**
   * A described filter's input; `descriptor` is the same-named field's, null when there is none.
   * The first matching `resolvers` entry (`filters()` passes its one `filterResolvers()` build;
   * omitted, the list is built for this call). Override it to decide one filter outright and return
   * `super.filterInput(filter, descriptor, resolvers)` for the rest.
   */
  filterInput(
    filter: FilterDescriptor,
    descriptor: FieldDescriptor | null,
    resolvers: ItemList<FilterResolver> = this.filterResolvers()
  ): Filter['input'] {
    return resolveFilterInput(filter, descriptor, resolvers);
  }

  /**
   * One filter per described filter, its input from `filterInput()`, rendered by `filterInputs()`.
   * Labelled by the server's `label`, else the same-named field descriptor's (server-translated)
   * label, else the humanized key. Negatable as the descriptor says, else when it is a boolean filter
   * or named after a boolean field. Reads the field descriptors directly rather than building
   * `fields()`, so a label changed in a `fields()` override does not reach the filter; set the
   * filter's label with `patchFilter()` instead.
   */
  filters(): ItemList<Filter> {
    const filters = new ItemList<Filter>();
    const descriptor = this.descriptor;
    const described = descriptor?.filters;

    if (!descriptor || !described?.length) return filters;

    const resolvers = this.filterResolvers();

    described.forEach((filter, index) => {
      const field = descriptor.fields.find((candidate) => candidate.name === filter.key) ?? null;

      filters.add(
        filter.key,
        {
          label: filter.label ?? field?.label ?? humanize(filter.key),
          input: this.filterInput(filter, field, resolvers),
          kind: filter.kind,
          negatable: filter.negatable ?? (filter.kind === 'boolean' || field?.kind === 'boolean'),
          ...(filter.required ? { required: true } : {}),
          ...(filter.default !== undefined ? { default: filter.default } : {}),
        },
        (described.length - index) * 10
      );
    });

    return filters;
  }

  /**
   * The operations offered on rows and on the selection, see `ResourceAction`. Built in, rows only:
   * `edit` and the destructive `delete`, each for the records whose descriptor `rowAbilities`
   * attribute is truthy; neither without `rowAbilities`. Set the `delete`'s `scope` to `'both'` to
   * offer it on the selection too.
   */
  resourceActions(): ItemList<ResourceAction<M>> {
    const items = new ItemList<ResourceAction<M>>();
    const abilities = this.descriptor?.rowAbilities;

    if (abilities?.edit) items.add('edit', editAction<M>(abilities.edit), 100);
    if (abilities?.delete) items.add('delete', deleteAction<M>(abilities.delete), 90);

    return items;
  }

  toolbar(_state: ResourceListState<M>): ItemList<Mithril.Children> {
    return new ItemList<Mithril.Children>();
  }

  /**
   * Extra list request parameters, e.g. `{ include: 'groups' }`, merged under the list's own.
   */
  query(): Record<string, unknown> {
    return {};
  }

  /**
   * Whether the actor may create records of this type. False until the descriptor is loaded.
   */
  canCreate(): boolean {
    return !!this.descriptor?.capabilities.create;
  }

  /**
   * Whether tables of this type offer a CSV export. Defaults to whether the actor may list the type,
   * since the export only pages through the same list endpoint. Override it to narrow the audience,
   * e.g. for types with personal data. False until the descriptor is loaded.
   */
  canExport(): boolean {
    return !!this.descriptor?.capabilities.list;
  }

  /**
   * A short human name for one record, in modal titles, confirmations and the bulk summary. Defaults
   * to `recordLabel()`.
   */
  recordLabel(model: M): string {
    return recordLabel(model);
  }

  /**
   * The name of `count` records of this type, e.g. "Group" for 1 ("Create Group") and "Groups" for
   * more (the search placeholder, the table caption): the descriptor's server-translated `label`
   * (`one` for 1, else `other`), else the humanized type for any count.
   */
  label(count: number): string {
    const label = this.descriptor?.label;

    if (label) return count === 1 ? label.one : label.other;

    return humanize(this.type);
  }
}
