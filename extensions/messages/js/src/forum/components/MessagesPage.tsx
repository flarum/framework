import app from 'flarum/forum/app';
import Page, { IPageAttrs } from 'flarum/common/components/Page';
import PageStructure from 'flarum/forum/components/PageStructure';
import Mithril from 'mithril';
import DialogList from './DialogList';
import Dialog from '../../common/models/Dialog';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Stream from 'flarum/common/utils/Stream';
import InfoTile from 'flarum/common/components/InfoTile';
import MessagesSidebar from './MessagesSidebar';
import MessagesPageHero from './MessagesPageHero';
import DialogSection from './DialogSection';
import listItems from 'flarum/common/helpers/listItems';
import ItemList from 'flarum/common/utils/ItemList';
import Dropdown from 'flarum/common/components/Dropdown';
import Button from 'flarum/common/components/Button';
import Tooltip from 'flarum/common/components/Tooltip';
import classList from 'flarum/common/utils/classList';
import { openQueuedComposeLink } from '../utils/openComposeLink';
import MessageStreamState from '../states/MessageStreamState';
import ComposerState from 'flarum/forum/states/ComposerState';

export interface IMessagesPageAttrs extends IPageAttrs {}

export default class MessagesPage<CustomAttrs extends IMessagesPageAttrs = IMessagesPageAttrs> extends Page<CustomAttrs> {
  protected selectedDialog = Stream<Dialog | null>(null);
  protected currentDialogId: string | null = null;
  protected loadingDialog = false;
  protected messages: MessageStreamState | null = null;
  /**
   * The permalinked message, taken from the route once. The stream drops it
   * from the address after opening on it, and the route's own copy would
   * still say it afterwards.
   */
  protected near: number | null = null;
  protected sizeObserver: ResizeObserver | null = null;
  protected screen: string | null = null;
  protected onResize = () => {
    // Across a breakpoint the header's back button leads somewhere else.
    if (this.screen !== (this.screen = app.screen())) m.redraw();

    this.fitToViewport();
  };

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    if (!app.session.user) {
      // Staying on this address, so the reload after logging in opens it.
      setTimeout(() => app.modal.show(() => import('flarum/forum/components/LogInModal')), 0);
      return;
    }

    app.current.set('noTagsList', true);

    // Before the list loads, so the page and its hero are laid out for the conversation from the start.
    this.currentDialogId = m.route.param('id') || null;

    openQueuedComposeLink();

    if (app.dialogs.hasItems()) {
      this.initDialog();
    } else {
      const page = app.current;

      // The list failing is no reason not to open a conversation the address names.
      app.dialogs
        .refresh()
        .catch(() => {})
        .then(() => this.initDialog(page));
    }
  }

  dialogRequestParams() {
    return {
      include: 'users.groups,groups',
    };
  }

  /**
   * @param page The page this was asked for on: the member may have gone
   *             elsewhere by the time the list or the conversation loads.
   */
  protected async initDialog(page = app.current) {
    if (app.current !== page) return;

    const dialogId = m.route.param('id');
    this.currentDialogId = dialogId;

    const title = app.translator.trans('flarum-messages.forum.messages_page.title', {}, true);

    let dialog: Dialog | null = null;

    if (dialogId) {
      dialog = app.store.getById<Dialog>('dialogs', dialogId) || null;

      // Not seen yet, or seen only through a message, without its participants.
      if (!dialog?.users()) {
        this.loadingDialog = true;
        m.redraw();

        try {
          dialog = await app.store.find<Dialog>('dialogs', encodeURIComponent(dialogId), this.dialogRequestParams());
        } catch {
          // Gone, or not theirs; the request's own alert says which. Back to the list.
          this.loadingDialog = false;
          if (app.current === page) m.route.set(app.route('messages'));

          return;
        }

        this.loadingDialog = false;

        if (app.current !== page) return;
      }
    }

    this.selectedDialog(dialog);
    app.current.set('dialog', dialog);

    if (dialog) {
      this.near = parseInt(m.route.param('near')) || null;
      this.messages = new MessageStreamState(this.messageRequestParams(dialog));

      app.setTitle(dialog.title());
      app.history.push('dialog', dialog.title());
    } else {
      app.setTitle(title);
      app.history.push('messages', title);
    }

    m.redraw();
  }

  messageRequestParams(dialog: Dialog): any {
    const params: any = {
      filter: { dialog: dialog.id() },
      sort: '-number',
    };

    if (this.near) {
      params.page = { near: this.near };
    }

    return params;
  }

  /** Brings in the notice of a change to the conversation, once the stream is at its end. */
  dialogChanged(): void {
    this.messages?.catchUp().then(() => m.redraw());
  }

  oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.oncreate(vnode);

    this.screen = app.screen();
    window.addEventListener('resize', this.onResize);

    // The composer docked under the page takes its height off the page's, and
    // can be resized without a redraw.
    this.sizeObserver = new ResizeObserver(this.onResize);
    const composer = document.getElementById('composer');
    if (composer) this.sizeObserver.observe(composer);

    this.fitToViewport();
  }

  onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onremove(vnode);

    window.removeEventListener('resize', this.onResize);
    this.sizeObserver?.disconnect();
  }

  /**
   * Fits the list and the conversation to the screen, so that only they
   * scroll: a scrolling area inside a scrolling page is hard to find and use
   * on a touch screen. What is above them varies, so it is measured.
   */
  fitToViewport(): void {
    const content = this.element?.querySelector<HTMLElement>('.MessagesPage-content');

    if (!content) return;

    const top = content.getBoundingClientRect().top + window.scrollY;
    // What the app keeps free at the bottom of the screen for a minimised
    // composer, and what a composer docked there takes.
    const below = ['app', 'content'].reduce((sum, id) => {
      const element = document.getElementById(id);

      return sum + ((element && parseInt(getComputedStyle(element).paddingBottom, 10)) || 0);
    }, 0);
    // Never below nothing, as under a composer taller than the room: the
    // stylesheet's minimum then applies.
    const height = Math.max(0, Math.floor(window.innerHeight - top - below)) + 'px';

    if (content.style.getPropertyValue('--messages-content-height') === height) return;

    // Someone reading the latest messages keeps them in view as the room
    // changes, as when the composer opens under them.
    const stream = content.querySelector<HTMLElement>('.MessageStream');
    const atEnd = stream && stream.scrollHeight - stream.scrollTop - stream.clientHeight < 2;

    content.style.setProperty('--messages-content-height', height);

    if (stream && atEnd) stream.scrollTop = stream.scrollHeight;
  }

  onupdate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onupdate(vnode);

    this.fitToViewport();

    // Scroll the dialog list to the active dialog item if present and not visible.
    const dialogElement = this.element.querySelector('.DialogListItem.active');
    const container = this.element.querySelector('.DialogList');

    if (dialogElement && container && $(container).offset()!.top + container.clientHeight <= $(dialogElement).offset()!.top) {
      dialogElement.scrollIntoView();
    }
  }

  view() {
    if (!app.session.user) {
      return <div className="MessagesPage" />;
    }

    return (
      <PageStructure
        className={classList('MessagesPage Page--vertical', {
          'MessagesPage--dialog': this.currentDialogId,
          'MessagesPage--composing': app.composer.position === ComposerState.Position.NORMAL,
        })}
        loading={false}
        hero={this.hero.bind(this)}
        sidebar={() => <MessagesSidebar />}
      >
        {app.dialogs.isInitialLoading() ? (
          <LoadingIndicator />
        ) : !app.dialogs.hasItems() && !this.selectedDialog() && !this.loadingDialog ? (
          <InfoTile icon="far fa-envelope-open">{app.translator.trans('flarum-messages.forum.messages_page.empty_text')}</InfoTile>
        ) : (
          <div
            className={classList('MessagesPage-content', {
              'MessagesPage-content--onDialog': this.currentDialogId,
            })}
          >
            {this.contentItems().toArray()}
          </div>
        )}
      </PageStructure>
    );
  }

  hero(): Mithril.Children {
    return (
      <MessagesPageHero
        dialog={this.selectedDialog()}
        loading={!!this.currentDialogId && !this.selectedDialog()}
        onchange={() => this.dialogChanged()}
        onleave={() => m.route.set(app.route('messages'))}
      />
    );
  }

  contentItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'sidebar',
      <div className="MessagesPage-sidebar" key="sidebar">
        <div className="IndexPage-toolbar" key="toolbar">
          <ul className="IndexPage-toolbar-view">{listItems(this.viewItems().toArray())}</ul>
          <ul className="IndexPage-toolbar-action">{listItems(this.actionItems().toArray())}</ul>
        </div>
        <DialogList key="list" state={app.dialogs} activeDialog={this.selectedDialog()} />
      </div>,
      100
    );

    const dialog = this.selectedDialog();

    // Always something, keyed: Mithril throws on a null beside keyed children.
    if (dialog && this.messages) {
      items.add('dialog', <DialogSection key="dialog" dialog={dialog} state={this.messages} near={this.near} />, 80);
    } else if (this.loadingDialog) {
      items.add('dialog', <LoadingIndicator key="loading" display="block" />, 80);
    } else {
      items.add(
        'dialog',
        <div className="MessagesPage-noDialog" key="noDialog">
          <InfoTile icon="far fa-comments">{app.translator.trans('flarum-messages.forum.messages_page.no_dialog_text')}</InfoTile>
        </div>,
        80
      );
    }

    return items;
  }

  /**
   * Build an item list for the part of the toolbar which is concerned with how
   * the results are displayed. By default this is just a select box to change
   * the way discussions are sorted.
   */
  viewItems() {
    const items = new ItemList<Mithril.Children>();
    const sortMap = app.dialogs.sortMap();

    const sortOptions = Object.keys(sortMap).reduce((acc: any, sortId) => {
      const sort = sortMap[sortId];
      acc[sortId] = typeof sort !== 'string' ? sort.label : app.translator.trans(`flarum-messages.forum.index_sort.${sortId}_button`);
      return acc;
    }, {});

    items.add(
      'sort',
      <Dropdown
        buttonClassName="Button"
        label={sortOptions[app.dialogs.getParams()?.sort || 0] || Object.values(sortOptions)[0]}
        accessibleToggleLabel={app.translator.trans('flarum-messages.forum.index_sort.toggle_dropdown_accessible_label')}
      >
        {Object.keys(sortOptions).map((value) => {
          const label = sortOptions[value];
          const active = (app.dialogs.getParams().sort || Object.keys(sortMap)[0]) === value;

          return (
            <Button icon={active ? 'fas fa-check' : true} onclick={() => app.dialogs.changeSort(value)} active={active}>
              {label}
            </Button>
          );
        })}
      </Dropdown>
    );

    return items;
  }

  /**
   * Build an item list for the part of the toolbar which is about taking action
   * on the results. By default, this is just a "mark all as read" button.
   */
  actionItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'refresh',
      <Tooltip text={app.translator.trans('flarum-messages.forum.messages_page.refresh_tooltip')} container="body">
        <Button
          icon="fas fa-sync"
          className="Button Button--icon"
          onclick={() => {
            app.dialogs.refresh();
          }}
        />
      </Tooltip>
    );

    if (app.session.user) {
      items.add(
        'markAllAsRead',
        <Tooltip text={app.translator.trans('flarum-messages.forum.messages_page.mark_all_as_read_tooltip')} container="body">
          <Button icon="fas fa-check" className="Button Button--icon" onclick={() => app.dialogs.markAllAsRead()} />
        </Tooltip>
      );
    }

    return items;
  }
}
