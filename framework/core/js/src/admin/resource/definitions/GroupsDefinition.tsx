import app from '../../app';
import GroupBadge from '../../../common/components/GroupBadge';
import IconImageInput from '../../../common/components/IconImageInput';
import IconImageState from '../../../common/states/IconImageState';
import type Group from '../../../common/models/Group';
import type { ResourceAction } from '../../../common/resource/actions';
import ResourceDefinition from '../../../common/resource/ResourceDefinition';
import { patchInput } from '../../../common/resource/field';
import type { Field } from '../../../common/resource/types';
import type ItemList from '../../../common/utils/ItemList';

export default class GroupsDefinition extends ResourceDefinition<Group> {
  constructor(type: string = 'groups') {
    super(type);
  }

  fields(): ItemList<Field<Group>> {
    const fields = super.fields();

    fields.add(
      'badge',
      {
        label: null,
        column: { priority: 100, render: (group: Group) => <GroupBadge group={group} label={null} /> },
        input: false,
      },
      100
    );

    patchInput(fields, 'icon', { help: app.translator.trans('core.admin.groups.icon_text', { a: <a href={app.refs.fontawesome} tabindex="-1" /> }) });

    if (fields.has('icon')) {
      fields.add('iconImage', this.iconImageField() as Field<Group>, fields.getPriority('icon') - 1);
    }

    return fields;
  }

  /**
   * The image has its own endpoint, so it is uploaded once the group is saved. That endpoint
   * checks the same ability as `canEdit`.
   */
  iconImageField(): Field<Group, IconImageState> {
    return {
      label: app.translator.trans('core.admin.groups.fields.icon_image'),
      value: (group) => new IconImageState(group ?? app.store.createRecord<Group>(this.type)),
      serialize: () => ({}),
      isChanged: (state) => state.isDirty(),
      afterSave: (group, state, { errorHandler }) => state.save(group, { errorHandler }),
      input: ({ stream }) => (
        <div onremove={() => stream().dispose()}>
          <div className="helpText">{app.translator.trans('core.admin.groups.icon_image_text')}</div>
          <IconImageInput state={stream()} />
        </div>
      ),
      when: (group) => !group?.exists || group.attribute<boolean>('canEdit') !== false,
    };
  }

  resourceActions(): ItemList<ResourceAction<Group>> {
    const items = super.resourceActions();

    if (items.has('delete')) {
      items.setContent('delete', {
        ...items.get('delete'),
        scope: 'both',
        confirm: [
          app.translator.trans('core.admin.edit_group.delete_confirmation'),
          ' ',
          app.translator.trans('core.lib.resource.bulk.delete_confirmation'),
        ],
      });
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
