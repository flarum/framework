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

/** What the views of a resource type need, inferred from its descriptor. Subclasses and `extend()` override by key. */
export default class ResourceDefinition<M extends Model = Model> {
  /** Null until `load()` resolves. */
  descriptor: ResourceDescriptor | null = null;

  protected inputs: typeof ResourceInputs | null = null;

  constructor(readonly type: string) {}

  /**
   * A subclass imports a module that extends `RelationInput` after `await super.load()`: it needs the
   * inputs chunk.
   */
  async load(): Promise<this> {
    const [descriptor, inputs] = await Promise.all([loadDescriptor(this.type), import('./inputs')]);

    this.descriptor = descriptor;
    this.inputs = inputs;

    return this;
  }

  /** Give your own resolver a higher priority. */
  inputResolvers(): ItemList<InputResolver> {
    return this.loadedInputs('inputResolvers').defaultInputResolvers();
  }

  /** Override it to decide single fields, with the parent's result for the rest. */
  fieldInput(descriptor: FieldDescriptor, resolvers: ItemList<InputResolver> = this.inputResolvers()): Partial<Field<M>> | null {
    return resolveInput(descriptor, resolvers);
  }

  /** Register an input type here, or `extend()` this to do so for every resource. */
  formInputs(): InputFactory {
    const { InputFactory, defaultFormInputs } = this.loadedInputs('formInputs');

    return new InputFactory(defaultFormInputs());
  }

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

  /** The form inputs and table columns by field name. */
  fields(): ItemList<Field<M>> {
    if (!this.descriptor) {
      throw new Error(`ResourceDefinition(${this.type}): call load() before fields().`);
    }

    const resolvers = this.inputResolvers();

    return fieldsFromDescriptor<M>(this.descriptor, (descriptor) => this.fieldInput(descriptor, resolvers));
  }

  filterResolvers(): ItemList<FilterResolver> {
    return this.loadedInputs('filterResolvers').defaultFilterResolvers();
  }

  /** `descriptor` is the same-named field's. */
  filterInput(
    filter: FilterDescriptor,
    descriptor: FieldDescriptor | null,
    resolvers: ItemList<FilterResolver> = this.filterResolvers()
  ): Filter['input'] {
    return resolveFilterInput(filter, descriptor, resolvers);
  }

  /** A label changed in `fields()` does not reach the filter, see `patchFilter()`. */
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
          required: filter.required,
          default: filter.default,
        },
        (described.length - index) * 10
      );
    });

    return filters;
  }

  /** The built-in `edit` and `delete` need a `rowAbilities` attribute in the descriptor. */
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

  canCreate(): boolean {
    return !!this.descriptor?.capabilities.create;
  }

  /** By default everyone who may list the type. */
  canExport(): boolean {
    return !!this.descriptor?.capabilities.list;
  }

  /** Names one record in modal titles, confirmations and the bulk summary. */
  recordLabel(model: M): string {
    return recordLabel(model);
  }

  /** E.g. "Group" for 1 and "Groups" for more. */
  label(count: number): string {
    const label = this.descriptor?.label;

    if (label) return count === 1 ? label.one : label.other;

    return humanize(this.type);
  }
}
