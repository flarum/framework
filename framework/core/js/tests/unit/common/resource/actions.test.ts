import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import { isBulkAction, isRowAction, needsConfirmation } from '../../../../src/common/resource/runAction';
import { bootAdmin, descriptor, fd } from './fixtures';

class Thing extends Model {}

function thing(id: string, attributes: Record<string, unknown> = {}): Thing {
  return app.store.pushObject<Thing>({ type: 'things', id, attributes } as any)!;
}

function definition(extra: Record<string, unknown> = {}): ResourceDefinition<Thing> {
  const d = new ResourceDefinition<Thing>('things');
  d.descriptor = descriptor([fd('name', 'string', { writable: { create: true, update: true } })], extra);

  return d;
}

describe('resource actions', () => {
  beforeAll(() => {
    bootAdmin();
    app.store.models.things = Thing;
  });

  afterEach(() => jest.restoreAllMocks());

  test('rowAbilities give a row-only edit and a row-only destructive delete', () => {
    const actions = definition({ rowAbilities: { edit: 'mayEdit', delete: 'mayDelete' } }).resourceActions();
    const edit = actions.get('edit');
    const remove = actions.get('delete');

    expect(isRowAction(edit) && !isBulkAction(edit)).toBe(true);
    expect(isRowAction(remove) && !isBulkAction(remove)).toBe(true);
    expect(remove.destructive).toBe(true);
    expect(needsConfirmation(remove)).toBe(true);

    const yes = thing('1', { mayEdit: true, mayDelete: true });
    const no = thing('2', { canEdit: true, canDelete: true });

    expect([edit.applies!(yes), remove.applies!(yes)]).toEqual([true, true]);
    // The named attributes decide, not canEdit/canDelete.
    expect([edit.applies!(no), remove.applies!(no)]).toEqual([false, false]);
  });

  test('an ability the descriptor leaves out has no action', () => {
    const actions = definition({ rowAbilities: { delete: 'canDelete' } }).resourceActions();

    expect(actions.has('edit')).toBe(false);
    expect(actions.has('delete')).toBe(true);
    expect(definition({ rowAbilities: {} }).resourceActions().isEmpty()).toBe(true);
  });

  test('without rowAbilities there is no edit or delete action', () => {
    expect(definition().resourceActions().isEmpty()).toBe(true);
  });

  test('the edit and delete open the context’s edit and delete for a row', () => {
    const actions = definition({ rowAbilities: { edit: 'canEdit', delete: 'canDelete' } }).resourceActions();
    const context = { edit: jest.fn(), delete: jest.fn() } as any;
    const model = thing('4');

    actions.get('edit').open!(model, context);
    actions.get('delete').open!(model, context);

    expect(context.edit).toHaveBeenCalledWith(model);
    expect(context.delete).toHaveBeenCalledWith(model);
  });

  test('label(): the descriptor label by count, else the humanized type', () => {
    expect(definition({ label: { one: 'Widget', other: 'Widgets' } }).label(1)).toBe('Widget');
    expect(definition({ label: { one: 'Widget', other: 'Widgets' } }).label(0)).toBe('Widgets');
    expect(definition({ label: { one: 'Widget', other: 'Widgets' } }).label(3)).toBe('Widgets');
    expect(new ResourceDefinition('access-tokens').label(2)).toBe('Access tokens');
  });
});
