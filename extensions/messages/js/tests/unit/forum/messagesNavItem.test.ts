import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import PageState from 'flarum/common/states/PageState';
import User from 'flarum/common/models/User';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import '../../../src/forum/index';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  app.routes.messages = { path: '/messages' } as any;
  app.session.user = new User({ type: 'users', id: '1', attributes: {} });
});

function active(routeName: string): boolean {
  app.current = new PageState(null, { routeName });

  return !!(IndexSidebar.prototype.navItems().get('messages') as any).attrs.active;
}

// On phones the header shows the name of the active item.
it.each(['messages', 'dialog', 'dialog.message'])('is active on the %s route', (routeName) => {
  expect(active(routeName)).toBe(true);
});

it('is not active elsewhere', () => {
  expect(active('index')).toBe(false);
});
