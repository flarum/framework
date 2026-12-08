import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import m from 'mithril';
import Navigation from 'flarum/common/components/Navigation';
import PageState from 'flarum/common/states/PageState';
import addListBackButton from '../../../src/forum/addListBackButton';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  addListBackButton();
});

let history: any;

beforeEach(() => {
  history = app.history;
  (app as any).route = Object.assign(() => '/messages', app.route);
});

afterEach(() => {
  (app as any).history = history;
  jest.restoreAllMocks();
});

function back(options: { dialog: boolean; screen: string; previous?: string }): string | null | undefined {
  app.current = new PageState(null, options.dialog ? { dialog: {} } : {});
  jest.spyOn(app, 'screen').mockReturnValue(options.screen as any);
  (app as any).history = {
    canGoBack: () => true,
    getPrevious: () => (options.previous ? { name: options.previous, title: '' } : undefined),
    backUrl: () => '/elsewhere',
  };

  const navigation = Object.create(Navigation.prototype);
  navigation.attrs = { drawer: true };
  const items = navigation.items();

  return items.has('back') ? (items.get('back') as any).attrs.href : null;
}

describe('the header back button', () => {
  it.each(['phone', 'tablet'])('leads from a conversation reached from elsewhere to the list on a %s', (screen) => {
    expect(back({ dialog: true, screen, previous: 'index' })).toBe('/messages');
  });

  it('goes back as usual when the conversation was opened from the list', () => {
    expect(back({ dialog: true, screen: 'phone', previous: 'messages' })).toBe('/elsewhere');
  });

  it('goes back as usual where the list is beside the conversation', () => {
    expect(back({ dialog: true, screen: 'desktop', previous: 'index' })).toBe('/elsewhere');
  });

  it('goes back as usual from the list', () => {
    expect(back({ dialog: false, screen: 'phone', previous: 'index' })).toBe('/elsewhere');
  });
});

// Back from the list then leads where the member came from, not into the conversation again.
it('puts the list in the conversation’s place in the history', () => {
  const entry = { name: 'dialog', url: '/messages/dialog/1', title: 'alice' };
  const set = jest.spyOn(m.route, 'set').mockImplementation(() => {});

  back({ dialog: true, screen: 'phone', previous: 'index' });
  (app as any).history.getCurrent = () => entry;

  const navigation = Object.create(Navigation.prototype);
  navigation.attrs = { drawer: true };
  (navigation.items().get('back') as any).attrs.onclick({ preventDefault() {}, button: 0 });

  expect(entry).toMatchObject({ name: 'messages', url: '/messages' });
  expect(set).toHaveBeenCalledWith('/messages', undefined, { replace: true });
});
