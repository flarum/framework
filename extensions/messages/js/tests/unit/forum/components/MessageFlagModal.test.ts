import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import ItemList from 'flarum/common/utils/ItemList';
import UserControls from 'flarum/forum/utils/UserControls';
import type User from 'flarum/common/models/User';
import MessageFlagModal from '../../../../src/forum/components/MessageFlagModal';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

function actions(controls: ItemList<any>) {
  jest.spyOn(UserControls, 'moderationControls').mockReturnValue(controls);

  const author = app.store.pushObject({ type: 'users', id: '50', attributes: { username: 'bob' } } as any) as User;
  const modal = Object.create(MessageFlagModal.prototype);
  modal.dismissing = false;

  return modal.actionItems({ author: () => author } as any) as ItemList<any>;
}

describe('what a reader of a report can do', () => {
  // Suspend's item is there only for those who may suspend this author.
  it('dismisses, when they cannot suspend the author', () => {
    const items = actions(new ItemList());

    expect(items.has('dismiss')).toBe(true);
    expect(items.has('suspend')).toBe(false);
  });

  it('suspends the author too, when they may', () => {
    const controls = new ItemList<any>();
    controls.add('suspend', m('button', { icon: 'fas fa-ban' }, 'Suspend'));

    const items = actions(controls);

    expect(items.has('dismiss')).toBe(true);
    expect(items.get('suspend').attrs).toMatchObject({ icon: 'fas fa-ban', className: 'Button' });
  });
});
