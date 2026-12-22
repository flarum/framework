import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import DiscussionsUserPage from '../../../../src/forum/components/DiscussionsUserPage';
import UserPage from '../../../../src/forum/components/UserPage';
import Page from '../../../../src/common/components/Page';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';
import User from '../../../../src/common/models/User';
import { makeUser } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => {
  jest.restoreAllMocks();
});

/**
 * Each visit to a user's Discussions tab creates a new list state. The page
 * must unsubscribe the state it drops, or every visit leaves one behind on the
 * module-level deletion emitter.
 */
describe('DiscussionsUserPage releases the list states it drops', () => {
  function makePage(): DiscussionsUserPage {
    jest.spyOn(UserPage.prototype, 'show').mockImplementation(() => {});
    jest.spyOn(DiscussionListState.prototype, 'refresh').mockImplementation(() => Promise.resolve());

    return Object.create(DiscussionsUserPage.prototype);
  }

  function user(id: string, slug: string): User {
    return app.store.pushObject<User>(makeUser({ id, attributes: { slug } }))!;
  }

  test('showing another user destroys the previous state', () => {
    const page = makePage();
    page.show(user('1', 'alice'));
    const first = page.state;
    const destroy = jest.spyOn(first, 'destroy');

    page.show(user('2', 'bob'));

    expect(destroy).toHaveBeenCalledTimes(1);
    expect(page.state).not.toBe(first);
    expect(page.state.getParams().filter?.author).toBe('bob');
  });

  test('removing the page destroys its state', () => {
    jest.spyOn(Page.prototype, 'onremove').mockImplementation(() => {});
    const page = makePage();
    page.show(user('1', 'alice'));
    const destroy = jest.spyOn(page.state, 'destroy');

    page.onremove({} as any);

    expect(destroy).toHaveBeenCalledTimes(1);
  });
});
