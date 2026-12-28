/** An async chunk: `GroupsDefinition.load()` and `AccessTokensDefinition.load()` import it. */
import app from '../../app';
import GroupBadge from '../../../common/components/GroupBadge';
import IconImageInput from '../../../common/components/IconImageInput';
import IconImageState from '../../../common/states/IconImageState';
import type AccessToken from '../../../common/models/AccessToken';
import type Group from '../../../common/models/Group';
import type { ResourceAction } from '../../../common/resource/actions';
import { patchInput } from '../../../common/resource/field';
import type { Field } from '../../../common/resource/types';
import type ItemList from '../../../common/utils/ItemList';
import type GroupsDefinition from './GroupsDefinition';

export function addGroupFields(definition: GroupsDefinition, fields: ItemList<Field<Group>>): void {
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
    fields.add('iconImage', definition.iconImageField() as Field<Group>, fields.getPriority('icon') - 1);
  }
}

export function groupIconImageField(type: string): Field<Group, IconImageState> {
  return {
    label: app.translator.trans('core.admin.groups.fields.icon_image'),
    value: (group) => new IconImageState(group ?? app.store.createRecord<Group>(type)),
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

export function groupDeleteAction(action: ResourceAction<Group>): ResourceAction<Group> {
  return {
    ...action,
    scope: 'both',
    confirm: [
      app.translator.trans('core.admin.edit_group.delete_confirmation'),
      ' ',
      app.translator.trans('core.lib.resource.bulk.delete_confirmation'),
    ],
  };
}

export function accessTokenRevokeAction(): ResourceAction<AccessToken> {
  return {
    key: 'revoke',
    label: app.translator.trans('core.admin.access_tokens.revoke_button'),
    icon: 'fas fa-ban',
    destructive: true,
    scope: 'both',
    confirmTitle: (count) => app.translator.trans('core.admin.access_tokens.revoke.bulk_confirmation_title', { count }),
    confirm: (count) => app.translator.trans('core.admin.access_tokens.revoke.bulk_confirmation', { count }),
    applies: (token) => !!token.canDelete() && !token.isCurrent(),
    run: (token) => token.delete({}, { errorHandler: () => {} }),
    open: (token, context) => context.delete(token),
  };
}
