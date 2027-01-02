import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import ResourceFormModal from '../../../../src/admin/components/resource/ResourceFormModal';
import { extend } from '../../../../src/common/extend';
import Model from '../../../../src/common/Model';
import type InputFactory from '../../../../src/common/resource/inputs/InputFactory';
import RelationInput from '../../../../src/common/resource/inputs/RelationInput';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceForm from '../../../../src/common/resource/ResourceForm';
import type { InputResolver } from '../../../../src/common/resource/types';
import type ItemList from '../../../../src/common/utils/ItemList';
import { bootAdmin, descriptor, fd, modalAttrs, render, schemaDocument } from './fixtures';

class Thing extends Model {}

const things = descriptor([
  fd('title', 'string'),
  fd('rating', 'integer'),
  fd('status', 'string', { constraints: { enum: ['draft', 'live'] } }),
  fd('category', 'toOne', { relationship: { types: ['categories'] } }),
]);

beforeAll(() => {
  bootAdmin();
  app.store.models.things = Thing;
  app.request = jest.fn(async ({ url }: { url: string }) =>
    url.includes('/resource-schemas/') ? schemaDocument(things) : { data: [], links: {} }
  ) as any;
});

describe('an extension', () => {
  class ThingDefinition extends ResourceDefinition<Thing> {
    inputResolvers(): ItemList<InputResolver> {
      return super.inputResolvers().add('title', (field) => (field.name === 'title' ? { input: { type: 'textarea' } } : null), 100);
    }

    formInputs(): InputFactory {
      return super.formInputs().register('enum', () => m('.Swatches'));
    }
  }

  beforeAll(() => {
    extend(ResourceDefinition.prototype, 'formInputs', (inputs: InputFactory) => {
      inputs.register('stars', (spec) => m('input.Stars', { max: spec.stars }));
    });
    extend(ResourceDefinition.prototype, 'inputResolvers', (resolvers: ItemList<InputResolver>) => {
      resolvers.add('stars', (field) => (field.name === 'rating' ? { input: { type: 'stars', stars: 5 } } : null), 100);
    });
  });

  test.each<[string, any, (attrs: Record<string, unknown>) => Record<string, unknown>]>([
    ['ResourceForm', ResourceForm, (attrs) => attrs],
    ['ResourceFormModal', ResourceFormModal, modalAttrs],
  ])('adds inputs for every resource at boot and for its own in a subclass: %s', async (_, component, formAttrs) => {
    const { out } = await render(component, formAttrs({ definition: new ThingDefinition('things'), model: null }));

    expect(out).toHaveElement('.ResourceForm-field--rating .Stars[max=5]');
    expect(out).toHaveElement('.ResourceForm-field--title textarea');
    expect(out).toHaveElement('.ResourceForm-field--status .Swatches');
    expect(out).toHaveElement('.ResourceForm-field--category select');
  });

  test('replaces the inputs of one form', async () => {
    const definition = await new ResourceDefinition<Thing>('things').load();
    const inputs = definition.formInputs().register('text', () => m('.Custom'));
    const { out } = await render(ResourceForm, { definition, model: null, inputs });

    expect(out).toHaveElement('.ResourceForm-field--title .Custom');
  });

  test('extends the lazy RelationInput by its module path at boot', async () => {
    extend<RelationInput, 'view'>('flarum/common/resource/inputs/RelationInput', 'view', function (view: any) {
      view.children.push(m('span.CategoryHint', this.attrs.type));
    });
    // Stands in for webpack's export loader, which registers the module when its chunk is evaluated.
    flarum.reg.add('core', 'common/resource/inputs/RelationInput', RelationInput);

    const { out } = await render(ResourceForm, { definition: new ResourceDefinition<Thing>('things'), model: null });

    expect(out.first('.CategoryHint').textContent).toBe('categories');
  });
});
