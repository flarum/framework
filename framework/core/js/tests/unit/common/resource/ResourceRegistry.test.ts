import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceRegistry from '../../../../src/common/resource/ResourceRegistry';

class Widgets extends ResourceDefinition {}
class MoreWidgets extends Widgets {}

test('get() builds a new definition of the class registered last, or a plain one', () => {
  const registry = new ResourceRegistry(ResourceDefinition).register('widgets', Widgets).register('widgets', MoreWidgets);
  const definition = registry.get('widgets');

  expect(definition).toBeInstanceOf(MoreWidgets);
  expect(definition.type).toBe('widgets');
  expect(registry.get('widgets')).not.toBe(definition);
  expect(registry.definitionClass('widgets')).toBe(MoreWidgets);

  expect(registry.get('gadgets').constructor).toBe(ResourceDefinition);
  expect(registry.has('gadgets')).toBe(false);
  expect(registry.definitionClass('gadgets')).toBeNull();
});
