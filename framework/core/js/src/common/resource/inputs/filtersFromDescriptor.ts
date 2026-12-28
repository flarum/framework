import type Model from '../../Model';
import ItemList from '../../utils/ItemList';
import { humanize } from '../ResourceDefinition';
import type ResourceDefinition from '../ResourceDefinition';
import type { Filter, ResourceDescriptor } from '../types';

export function filtersFromDescriptor<M extends Model>(definition: ResourceDefinition<M>, descriptor: ResourceDescriptor): ItemList<Filter> {
  const filters = new ItemList<Filter>();
  const described = descriptor.filters ?? [];
  const resolvers = definition.filterResolvers();

  described.forEach((filter, index) => {
    const field = descriptor.fields.find((candidate) => candidate.name === filter.key) ?? null;

    filters.add(
      filter.key,
      {
        label: filter.label ?? field?.label ?? humanize(filter.key),
        input: definition.filterInput(filter, field, resolvers),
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
