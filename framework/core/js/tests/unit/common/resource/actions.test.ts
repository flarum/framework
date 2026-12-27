import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import { isBulkAction, isRowAction, needsConfirmation } from '../../../../src/common/resource/runAction';
import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor } from './fixtures';

class Thing extends Model {}

function definition(extra: Partial<ResourceDescriptor> = {}): ResourceDefinition<Thing> {
  const definition = new ResourceDefinition<Thing>('things');
  definition.descriptor = descriptor([], extra);

  return definition;
}

describe('ResourceDefinition', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  test('edit and delete are row actions for the records whose rowAbilities attribute is true', () => {
    const actions = definition({ rowAbilities: { edit: 'mayEdit', delete: 'mayDelete' } }).resourceActions();
    const thing = (attributes: Record<string, unknown>) => new Thing({ type: 'things', id: '1', attributes });

    actions.toArray().forEach((action) => {
      expect(isRowAction(action)).toBe(true);
      expect(isBulkAction(action)).toBe(false);
      expect(action.applies!(thing({ mayEdit: true, mayDelete: true }))).toBe(true);
      expect(action.applies!(thing({ canEdit: true, canDelete: true }))).toBe(false);
    });
    expect(needsConfirmation(actions.get('delete'))).toBe(true);
  });

  test('an ability that the descriptor leaves out has no action', () => {
    expect(
      Object.keys(
        definition({ rowAbilities: { delete: 'canDelete' } })
          .resourceActions()
          .toObject()
      )
    ).toEqual(['delete']);
    expect(definition().resourceActions().isEmpty()).toBe(true);
  });

  test('label() is the descriptor label for the count, else the humanized type', () => {
    const labelled = definition({ label: { one: 'Widget', other: 'Widgets' } });

    expect([0, 1, 3].map((count) => labelled.label(count))).toEqual(['Widgets', 'Widget', 'Widgets']);
    expect(new ResourceDefinition('access-tokens').label(2)).toBe('Access tokens');
  });
});
