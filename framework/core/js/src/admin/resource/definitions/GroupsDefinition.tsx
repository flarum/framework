import type Group from '../../../common/models/Group';
import type { ResourceAction } from '../../../common/resource/actions';
import ResourceDefinition from '../../../common/resource/ResourceDefinition';
import type { Field } from '../../../common/resource/types';
import type IconImageState from '../../../common/states/IconImageState';
import type ItemList from '../../../common/utils/ItemList';
import type * as FieldsAndActions from './fieldsAndActions';

export default class GroupsDefinition extends ResourceDefinition<Group> {
  protected fieldsAndActions: typeof FieldsAndActions | null = null;

  constructor(type: string = 'groups') {
    super(type);
  }

  async load(): Promise<this> {
    const [, fieldsAndActions] = await Promise.all([super.load(), import('./fieldsAndActions')]);

    this.fieldsAndActions = fieldsAndActions;

    return this;
  }

  protected loadedFieldsAndActions(caller: string): typeof FieldsAndActions {
    if (!this.fieldsAndActions) {
      throw new Error(`GroupsDefinition(${this.type}): call load() before ${caller}().`);
    }

    return this.fieldsAndActions;
  }

  fields(): ItemList<Field<Group>> {
    const fields = super.fields();

    this.loadedFieldsAndActions('fields').addGroupFields(this, fields);

    return fields;
  }

  /** The image has its own endpoint, so it is uploaded once the group is saved. */
  iconImageField(): Field<Group, IconImageState> {
    return this.loadedFieldsAndActions('iconImageField').groupIconImageField(this.type);
  }

  resourceActions(): ItemList<ResourceAction<Group>> {
    const items = super.resourceActions();

    if (items.has('delete')) {
      items.setContent('delete', this.loadedFieldsAndActions('resourceActions').groupDeleteAction(items.get('delete')));
    }

    return items;
  }

  recordLabel(group: Group): string {
    return group.nameSingular() || super.recordLabel(group);
  }

  /** A handful of records, nothing to export. */
  canExport(): boolean {
    return false;
  }
}
