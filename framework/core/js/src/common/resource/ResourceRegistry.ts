import type Model from '../Model';
import type ResourceDefinition from './ResourceDefinition';

export type ResourceDefinitionClass<M extends Model = any> = new (type: string) => ResourceDefinition<M>;

/** The definition class of each resource type, as the admin's `app.resources`; a type without one gets `fallback`. */
export default class ResourceRegistry {
  protected definitions = new Map<string, ResourceDefinitionClass>();

  constructor(protected readonly fallback: ResourceDefinitionClass) {}

  register<M extends Model>(type: string, definition: ResourceDefinitionClass<M>): this {
    this.definitions.set(type, definition);

    return this;
  }

  has(type: string): boolean {
    return this.definitions.has(type);
  }

  definitionClass<M extends Model>(type: string): ResourceDefinitionClass<M> | null {
    return (this.definitions.get(type) as ResourceDefinitionClass<M> | undefined) ?? null;
  }

  /** A new definition on each call; `await definition.load()` before using it. */
  get<M extends Model = Model>(type: string): ResourceDefinition<M> {
    return new (this.definitionClass<M>(type) ?? this.fallback)(type);
  }
}
