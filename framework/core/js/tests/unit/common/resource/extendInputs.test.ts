import { jest } from '@jest/globals';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import ResourceFormModal from '../../../../src/admin/components/resource/ResourceFormModal';
import { extend } from '../../../../src/common/extend';
import Model from '../../../../src/common/Model';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import { formGroup, inputId } from '../../../../src/common/resource/inputs/formGroup';
import type InputFactory from '../../../../src/common/resource/inputs/InputFactory';
import RelationInput from '../../../../src/common/resource/inputs/RelationInput';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceForm from '../../../../src/common/resource/ResourceForm';
import type { InputResolver } from '../../../../src/common/resource/types';
import type ItemList from '../../../../src/common/utils/ItemList';
import type PickerWithCount from './PickerWithCount';
import { bootAdmin, descriptor, fd, modalAttrs, render, schemaDocument } from './fixtures';

class Thing extends Model {}

const things = descriptor([
  fd('title', 'string'),
  fd('rating', 'integer'),
  fd('status', 'string', { constraints: { enum: ['draft', 'live'] } }),
  fd('category', 'toOne', { relationship: { types: ['categories'] } }),
]);

class ResolvingDefinition extends ResourceDefinition<Thing> {
  inputResolvers(): ItemList<InputResolver> {
    return super.inputResolvers().add('title', (field) => (field.name === 'title' ? { input: { type: 'textarea' } } : null), 100);
  }
}

const DEFINITIONS = [
  ['ResourceDefinition', ResourceDefinition, 'input'],
  ['a subclass that adds to super.inputResolvers()', ResolvingDefinition, 'textarea'],
] as [string, typeof ResourceDefinition<Thing>, string][];

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const FORMS = [
  ['ResourceForm', ResourceForm, (attrs: Record<string, unknown>) => attrs],
  ['ResourceFormModal', ResourceFormModal, modalAttrs],
] as [string, any, (attrs: Record<string, unknown>) => Record<string, unknown>][];

const restores: (() => void)[] = [];

function restoreAfterTest(prototype: any, method: string): void {
  const original = prototype[method];

  restores.push(() => (prototype[method] = original));
}

beforeAll(() => {
  bootAdmin();
  app.store.models.things = Thing;
  app.store.models.categories = Thing;
});

beforeEach(() => {
  clearDescriptorCache();
  app.request = jest.fn(({ url }: { url: string }) =>
    Promise.resolve(url.includes('/resource-schemas/') ? schemaDocument(things) : { data: [], links: {} })
  ) as any;
});

afterEach(() => {
  restores.splice(0).forEach((restore) => restore());
  jest.restoreAllMocks();
});

describe.each(FORMS)('%s', (_name, component, formAttrs) => {
  test('shows the loading indicator, then every field with its input in the first redraw', async () => {
    const controls = ['input[name=title]', 'input[name=rating]', 'select[name=status]', 'select[name=category]'];
    const out = mq(component, formAttrs({ definition: new ResourceDefinition<Thing>('things'), model: null }));
    const redraws: string[][] = [];

    jest.spyOn(m, 'redraw').mockImplementation((() => {
      out.redraw();
      redraws.push(controls.filter((control) => out.has(control)));
    }) as any);

    expect(out).toHaveElement('.LoadingIndicator');
    expect(out).not.toHaveElement('.ResourceForm-field');

    await flush();
    await flush();

    expect(redraws).toEqual([controls]);
    expect(out).not.toHaveElement('.LoadingIndicator');
  });

  test.each(DEFINITIONS)('renders an input an extension registered at boot, with %s', async (_name, Definition, titleControl) => {
    restoreAfterTest(ResourceDefinition.prototype, 'formInputs');
    restoreAfterTest(ResourceDefinition.prototype, 'inputResolvers');

    extend(ResourceDefinition.prototype, 'formInputs', (inputs: InputFactory) => {
      inputs.register('stars', (spec, ctx) =>
        formGroup(ctx, m('input.Stars', { id: inputId(ctx), type: 'range', max: spec.stars, value: ctx.stream() }), inputId(ctx))
      );
    });
    extend(ResourceDefinition.prototype, 'inputResolvers', (resolvers: ItemList<InputResolver>) => {
      resolvers.add('stars', (field) => (field.name === 'rating' ? { input: { type: 'stars', stars: 5 } } : null), 100);
    });

    const { out } = await render(component, formAttrs({ definition: new Definition('things'), model: null }));

    expect(out).toHaveElement('.ResourceForm-field--rating input.Stars[max=5]');
    expect(out.first('.ResourceForm-field--rating label').getAttribute('for')).toBe(out.first('input.Stars').id);
    expect(out).toHaveElement('.ResourceForm-field--status select');
    expect(out).toHaveElement(`.ResourceForm-field--title ${titleControl}`);
  });
});

test('an extension extends the lazy RelationInput by its module path at boot', async () => {
  restoreAfterTest(RelationInput.prototype, 'view');

  extend<RelationInput, 'view'>('flarum/common/resource/inputs/RelationInput', 'view', function (view: any) {
    view.children.push(m('span.CategoryHint', this.attrs.type));
  });

  // Stands in for webpack's export loader, which registers the module when its chunk is evaluated.
  flarum.reg.add('core', 'common/resource/inputs/RelationInput', RelationInput);

  const { out } = await render(ResourceForm, { definition: new ResourceDefinition<Thing>('things'), model: null });

  expect(out.first('.ResourceForm-field--category .CategoryHint').textContent).toBe('categories');
});

test("a definition loads an extension's RelationInput subclass and renders with it", async () => {
  class ThingDefinition extends ResourceDefinition<Thing> {
    protected Picker!: typeof PickerWithCount;

    async load(): Promise<this> {
      await super.load();
      this.Picker = (await import('./PickerWithCount')).default;

      return this;
    }

    formInputs(): InputFactory {
      return super
        .formInputs()
        .register('relation', (spec, ctx) =>
          formGroup(ctx, m(this.Picker, { type: spec.related, multiple: !!spec.multiple, stream: ctx.stream as any, name: ctx.name }))
        );
    }
  }

  const { out } = await render(ResourceForm, { definition: new ThingDefinition('things'), model: null });

  expect(out).toHaveElement('.ResourceForm-field--category select[name=category]');
  expect(out.first('.ResourceForm-field--category .PickerWithCount').textContent).toBe('0');
});
