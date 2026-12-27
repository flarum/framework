import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import MessageComposer from '../../../../src/forum/components/MessageComposer';
import openMessageComposer from '../../../../src/forum/utils/openMessageComposer';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

describe('openMessageComposer', () => {
  let show: jest.SpiedFunction<typeof app.composer.show>;
  const dialogs = { hasItems: jest.fn(), revalidate: jest.fn(), refresh: jest.fn() };
  const messageIn = (id: string) => ({ dialog: () => ({ id: () => id }) });

  beforeEach(() => {
    app.composer.clear();
    app.dialogs = dialogs as any;
    show = jest.spyOn(app.composer, 'show').mockImplementation(async () => {});
  });

  afterEach(() => {
    jest.restoreAllMocks();
    dialogs.hasItems.mockReset();
    dialogs.revalidate.mockReset();
    dialogs.refresh.mockReset();
  });

  it('opens an empty message from the member without being given anything', async () => {
    expect(await openMessageComposer()).toBe(true);

    expect(app.composer.body.componentClass).toBe(MessageComposer);
    expect(app.composer.body.attrs.user).toBe(app.session.user);
    expect(show).toHaveBeenCalledTimes(1);
  });

  it('passes on what it is given, in place of its own', async () => {
    const recipients = [app.session.user!];
    const onsubmit = () => {};

    await openMessageComposer({ recipients, onsubmit });

    expect(app.composer.body.attrs).toEqual({ user: app.session.user, recipients, onsubmit });
  });

  it('brings a new conversation into a list that has loaded', async () => {
    await openMessageComposer();
    dialogs.hasItems.mockReturnValue(true);
    app.composer.body.attrs.onsubmit(messageIn('5'));

    expect(dialogs.revalidate).toHaveBeenCalledTimes(1);
    expect(dialogs.refresh).not.toHaveBeenCalled();
  });

  it('loads an empty list only when the page stays, as going to the conversation loads it', async () => {
    await openMessageComposer();
    dialogs.hasItems.mockReturnValue(false);
    jest.spyOn(m.route, 'param').mockReturnValue('5' as any);

    app.composer.body.attrs.onsubmit(messageIn('6'));
    expect(dialogs.refresh).not.toHaveBeenCalled();

    app.composer.body.attrs.onsubmit(messageIn('5'));
    expect(dialogs.refresh).toHaveBeenCalledTimes(1);
  });

  it('shows what the member keeps writing instead, and says it did not open', async () => {
    const draft = { attrs: {} };
    app.composer.body = draft;
    jest.spyOn(app.composer, 'needsExitConfirmation').mockReturnValue(true);
    jest.spyOn(app.composer, 'confirmExit').mockResolvedValue(false);

    expect(await openMessageComposer()).toBe(false);

    expect(app.composer.body).toBe(draft);
    expect(show).toHaveBeenCalledTimes(1);
  });
});
