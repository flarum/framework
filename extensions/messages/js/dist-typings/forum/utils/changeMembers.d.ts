import type Group from 'flarum/common/models/Group';
import type User from 'flarum/common/models/User';
import type Dialog from '../../common/models/Dialog';
export default function changeMembers(dialog: Dialog, change: 'add' | 'remove', users: User[], groups?: Group[]): Promise<Dialog>;
