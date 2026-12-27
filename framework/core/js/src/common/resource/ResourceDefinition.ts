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
import { resolveFilterInput, resolveInput } from './resolvers';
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
 * Everything a view needs to know about a resource type, inferred from the server's descriptor.
 * Subclasses (and `extend()`) override by key.
 */
export default class ResourceDefinition<M extends Model = Model> {
  /** Null until `load()` resolves. */
  descriptor: ResourceDescriptor | null = null;

  protected inputs: typeof ResourceInputs | null = null;

  constructor(readonly type: string) {}

  /**
   * Fetch the descriptor (memoized per session) and the inputs chunk. Rejects when either fails;
   * calling it again retries.
   *
   * A subclass that needs more, such as a module with its own `RelationInput` subclass, loads it after
   * `await super.load()`: that module can only import from the inputs chunk once it is there.
   */
  async load(): Promise<this> {
    const [descriptor, inputs] = await Promise.all([loadDescriptor(this.type), import('./inputs')]);

    this.descriptor = descriptor;
    this.inputs = inputs;

    return this;
  }

  /**
   * Maps described fields to inputs, see `defaultInputResolvers()`. Add a keyed resolver with a higher
   * priority to handle your fields. Throws before `load()`.
   */
  inputResolvers(): ItemList<InputResolver> {
    return this.loadedInputs('inputResolvers').defaultInputResolvers();
  }

  /**
   * A described field's input and the value, serialize and column overrides that go with it; null or `{
   * input: false }` for no input. Override it to decide single fields outright, returning the parent's
   * result for the rest. Without `resolvers` it throws before `load()`.
   */
  fieldInput(descriptor: FieldDescriptor, resolvers: ItemList<InputResolver> = this.inputResolvers()): Partial<Field<M>> | null {
    return resolveInput(descriptor, resolvers);
  }

  /**
   * The input factory this resource's forms render with. Register a type here to add or replace an
   * input in every form of the resource, or `extend()` this at boot to do so for every resource. Throws
   * before `load()`.
   */
  formInputs(): InputFactory {
    const { InputFactory, defaultFormInputs } = this.loadedInputs('formInputs');

    return new InputFactory(defaultFormInputs());
  }

  /** The input factory the filter bar renders with. Throws before `load()`. */
  filterInputs(): InputFactory {
    const { InputFactory, bareFilterInput, defaultFilterInputs, rangeFilterInput } = this.loadedInputs('filterInputs');

    return new InputFactory(defaultFilterInputs(), bareFilterInput).register('range', rangeFilterInput);
  }

  protected loadedInputs(caller: string): typeof ResourceInputs {
    if (!this.inputs) {
      throw new Error(`ResourceDefinition(${this.type}): call load() before ${caller}().`);
    }

    return this.inputs;
  }

  /** The form inputs and table columns by field name. Throws before `load()`. */
  fields(): ItemList<Field<M>> {
    if (!this.descriptor) {
      throw new Error(`ResourceDefinition(${this.type}): call load() before fields().`);
    }

    const resolvers = this.inputResolvers();

    return fieldsFromDescriptor<M>(this.descriptor, (descriptor) => this.fieldInput(descriptor, resolvers));
  }

  /** Maps described filters to inputs, extended like `inputResolvers()`. Throws before `load()`. */
  filterResolvers(): ItemList<FilterResolver> {
    return this.loadedInputs('filterResolvers').defaultFilterResolvers();
  }

  /**
   * A described filter's input; `descriptor` is the same-named field's, null when there is none.
   * Overridden like `fieldInput()`. Without `resolvers` it throws before `load()`.
   */
  filterInput(
    filter: FilterDescriptor,
    descriptor: FieldDescriptor | null,
    resolvers: ItemList<FilterResolver> = this.filterResolvers()
  ): Filter['input'] {
    return resolveFilterInput(filter, descriptor, resolvers);
  }

  /**
   * One filter per described filter. A label changed in `fields()` does not reach the filter; set it
   * with `patchFilter()`.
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
   * The operations offered on rows and on the selection. The built-in `edit` and `delete` are for rows
   * only, listed when the descriptor names a `rowAbilities` attribute for them, each for the records
   * where it is truthy. Set the `delete`'s `scope` to `'both'` to offer it on the selection too.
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

  /** Extra list request parameters, e.g. `{ include: 'groups' }`, merged under the list's own. */
  query(): Record<string, unknown> {
    return {};
  }

  /** False until the descriptor is loaded. */
  canCreate(): boolean {
    return !!this.descriptor?.capabilities.create;
  }

  /**
   * Whether tables of this type offer a CSV export, by default to everyone who may list the type.
   * Override it to narrow the audience, e.g. for types with personal data.
   */
  canExport(): boolean {
    return !!this.descriptor?.capabilities.list;
  }

  /** Names one record in modal titles, confirmations and the bulk summary. */
  recordLabel(model: M): string {
    return recordLabel(model);
  }

  /** The name of `count` records of this type, e.g. "Group" for 1 and "Groups" for more. */
  label(count: number): string {
    const label = this.descriptor?.label;

    if (label) return count === 1 ? label.one : label.other;

    return humanize(this.type);
  }
}
