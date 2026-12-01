import app from 'flarum/forum/app';
import type Mithril from 'mithril';
import Link from 'flarum/common/components/Link';
import username from 'flarum/common/helpers/username';
import punctuateSeries from 'flarum/common/helpers/punctuateSeries';
import extractText from 'flarum/common/utils/extractText';
import type DialogMessage from '../../common/models/DialogMessage';
import type User from 'flarum/common/models/User';
import type Group from 'flarum/common/models/Group';

const KEYS: Record<string, string> = {
  userLeft: 'user_left_text',
  usersAdded: 'users_added_text',
  usersRemoved: 'users_removed_text',
  groupsAdded: 'groups_added_text',
  groupsRemoved: 'groups_removed_text',
};

/**
 * What a notice in a conversation says happened. In plain words for a
 * preview, otherwise with links to the members.
 */
export default function describeEvent(message: DialogMessage, plain: true): string;
export default function describeEvent(message: DialogMessage, plain?: false): Mithril.Children;
export default function describeEvent(message: DialogMessage, plain: boolean = false): Mithril.Children {
  const user = message.user() || null;
  const data = message.eventData();

  const person = (member: User | null) => {
    const name = username(member);

    return plain || !member ? name : <Link href={app.route.user(member)}>{name}</Link>;
  };

  // Named as deleted only when none of them can be found any more.
  const users = (message.eventUsers() || []).filter(Boolean) as User[];
  const groups = (message.eventGroups() || []).filter(Boolean) as Group[];

  const params = {
    username: person(user),
    name: data.name,
    users: punctuateSeries(users.length ? users.map(person) : [person(null)]),
    groups: punctuateSeries(groups.map((group) => group.namePlural())),
  };

  const type = message.type() as string;
  let key: string | undefined = Object.prototype.hasOwnProperty.call(KEYS, type) ? KEYS[type] : undefined;

  if (message.type() === 'renamed') {
    key = data.name ? 'renamed_text' : 'name_removed_text';
  }

  if (!key || (message.type()!.startsWith('groups') && !groups.length)) return '';

  const description = app.translator.trans('flarum-messages.forum.messages_page.stream.' + key, params);

  return plain ? extractText(description) : description;
}
