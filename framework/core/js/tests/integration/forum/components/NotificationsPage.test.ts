import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import NotificationsPage from '../../../../src/forum/components/NotificationsPage';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  app.translator.addTranslations({ 'core.forum.notifications.title': 'Notifications' });
});

afterEach(() => jest.restoreAllMocks());

describe('NotificationsPage', () => {
  it('replaces the title and count of the page before it', () => {
    jest.spyOn(app.notifications, 'load').mockResolvedValue(undefined);
    app.setTitle('A discussion');
    app.setTitleCount(3);

    new NotificationsPage().oninit({ attrs: {} } as any);

    expect(app.title).toBe('Notifications');
    expect(app.titleCount).toBe(0);
  });
});
