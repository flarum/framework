import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';
import Stream from 'flarum/common/utils/Stream';
import Dialog from '../../../../src/common/models/Dialog';
import DialogMessage from '../../../../src/common/models/DialogMessage';
import DialogListState from '../../../../src/forum/states/DialogListState';
import MessagesPage from '../../../../src/forum/components/MessagesPage';
import MessageStreamState from '../../../../src/forum/states/MessageStreamState';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  (app.store.models as any).dialogs = Dialog;
  (app.store.models as any)['dialog-messages'] = DialogMessage;
});

let dialog: Dialog;

beforeEach(() => {
  (app as any).dialogs = new DialogListState({});

  dialog = app.store.pushObject<Dialog>({ type: 'dialogs', id: '1', attributes: {} } as any)!;
  (app.dialogs as any).pages = [{ number: 1, items: [dialog] }];
});

/** The page once its list has loaded, without running its lifecycle. */
function page(state: { selectedDialog?: Dialog | null; loadingDialog?: boolean } = {}): MessagesPage {
  return Object.assign(Object.create(MessagesPage.prototype), {
    selectedDialog: Stream(state.selectedDialog ?? null),
    loadingDialog: state.loadingDialog ?? false,
    currentDialogId: null,
    messages: state.selectedDialog ? new MessageStreamState({ filter: { dialog: state.selectedDialog.id() } }) : null,
    near: null,
  });
}

/** What the page shows side by side, by key. */
const shown = (page: MessagesPage) => (page.view() as any).children[0].children.map((child: any) => child.key);

describe('the messages page, once the list has loaded', () => {
  // Hidden but for a desktop, where there is room beside the list.
  it('shows the list with a prompt to choose a conversation when none is open', () => {
    expect(shown(page())).toEqual(['sidebar', 'noDialog']);
  });

  it('shows the open conversation beside the list', () => {
    expect(shown(page({ selectedDialog: dialog }))).toEqual(['sidebar', 'dialog']);
  });

  it('shows the conversation loading beside the list', () => {
    expect(shown(page({ loadingDialog: true }))).toEqual(['sidebar', 'loading']);
  });
});

it('says when the composer is open over the page', () => {
  const position = app.composer.position;
  const className = () => (page().view() as any).attrs.className;

  app.composer.position = 'normal';
  expect(className()).toContain('MessagesPage--composing');

  app.composer.position = 'minimized';
  expect(className()).not.toContain('MessagesPage--composing');

  app.composer.position = position;
});

describe('opening the messages page', () => {
  let history: any;

  beforeEach(() => {
    history = app.history;
    (app as any).history = { push: jest.fn(), getPrevious: () => undefined };
  });

  afterEach(() => {
    (app as any).history = history;
    jest.restoreAllMocks();
  });

  async function opened(screen: 'phone' | 'tablet' | 'desktop', params: Record<string, string> = {}) {
    jest.spyOn(app, 'screen').mockReturnValue(screen);
    jest.spyOn(m.route, 'param').mockImplementation(((key: string) => params[key]) as any);

    const instance = page();
    instance.currentDialogId = params.id ?? null;
    await (instance as any).initDialog();

    return instance as any;
  }

  // Opening one behind the list, or beside it, would mark it read without the member choosing it.
  it.each(['phone', 'tablet', 'desktop'] as const)('opens no conversation of its own on a %s', async (screen) => {
    const instance = await opened(screen);

    expect(instance.selectedDialog()).toBeNull();
    expect((instance.hero() as any).attrs.dialog).toBeNull();
    expect((app.history.push as jest.Mock).mock.calls[0][0]).toBe('messages');
  });

  it('asks for the conversation in the address by its encoded id', async () => {
    const find = jest.spyOn(app.store, 'find').mockResolvedValue(dialog as any);

    await opened('desktop', { id: '1/a?b#c' });

    expect(find).toHaveBeenCalledWith('dialogs', '1%2Fa%3Fb%23c', expect.anything());
  });

  it('opens on the permalinked message', async () => {
    dialog.pushData({ relationships: { users: { data: [] } } } as any);

    const instance = await opened('phone', { id: '1', near: '7' });

    expect(instance.near).toBe(7);
    expect(instance.messages.getParams().page).toEqual({ near: 7 });
    expect((app.history.push as jest.Mock).mock.calls[0][0]).toBe('dialog');
  });

  it('catches the stream up after the conversation changed', () => {
    const instance = page({ selectedDialog: dialog }) as any;
    const catchUp = jest.spyOn(instance.messages, 'catchUp').mockResolvedValue(undefined);

    (instance.hero() as any).attrs.onchange();

    expect(catchUp).toHaveBeenCalled();
  });

  it('leaves the page the member went on to alone', async () => {
    const elsewhere = app.current;
    jest.spyOn(app.store, 'find').mockImplementation((async () => {
      app.current = new (elsewhere.constructor as any)(null);
      return dialog;
    }) as any);
    jest.spyOn(m.route, 'param').mockImplementation(((key: string) => ({ id: '2' } as any)[key]) as any);

    const instance = page() as any;
    await instance.initDialog();

    expect(app.current.get('dialog')).toBeUndefined();
    expect(app.history.push).not.toHaveBeenCalled();
    app.current = elsewhere;
  });

  it('leaves the page alone when the member went on before the list loaded', async () => {
    const messagesPage = app.current;
    const find = jest.spyOn(app.store, 'find');
    app.current = new (messagesPage.constructor as any)(null);

    const instance = page() as any;
    await instance.initDialog(messagesPage);

    expect(find).not.toHaveBeenCalled();
    expect(instance.currentDialogId).toBeNull();
    expect(app.history.push).not.toHaveBeenCalled();
    app.current = messagesPage;
  });

  it('heads the open conversation', () => {
    const instance = page({ selectedDialog: dialog }) as any;

    expect((instance.hero() as any).attrs.dialog).toBe(dialog);
  });

  it('heads a conversation the address names as loading until it has', () => {
    const instance = page() as any;
    instance.currentDialogId = '1';

    expect((instance.hero() as any).attrs.loading).toBe(true);

    instance.selectedDialog(dialog);
    expect((instance.hero() as any).attrs.loading).toBe(false);
  });

  it('heads the list as the list', () => {
    expect((page() as any).hero().attrs.loading).toBe(false);
  });

  it('heads a conversation the address names as loading before the list has loaded', () => {
    const current = app.current;
    (app.dialogs as any).pages = [];
    jest.spyOn(m.route, 'param').mockImplementation(((key: string) => ({ id: '1' } as any)[key]) as any);
    jest.spyOn(app.dialogs, 'refresh').mockReturnValue(new Promise(() => {}));

    const instance = page() as any;
    instance.oninit({ attrs: {} });

    expect(instance.hero().attrs.loading).toBe(true);
    expect((instance.view() as any).attrs.className).toContain('MessagesPage--dialog');
    app.current = current;
  });
});

describe('the messages page, for a guest', () => {
  beforeEach(() => {
    app.session.user = null;
    jest.useFakeTimers();
  });

  afterEach(() => {
    jest.useRealTimers();
    jest.restoreAllMocks();
  });

  // As from the link in a new message email, while logged out.
  it('asks them to log in where they are', () => {
    const show = jest.spyOn(app.modal, 'show').mockImplementation(async () => {});
    const set = jest.spyOn(m.route, 'set').mockImplementation(() => {});

    mq(MessagesPage, { routeName: 'dialog' });
    jest.runAllTimers();

    expect(show).toHaveBeenCalled();
    expect(set).not.toHaveBeenCalled();
  });
});
