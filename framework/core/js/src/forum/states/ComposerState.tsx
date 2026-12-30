import app from '../../forum/app';
import type Mithril from 'mithril';
import subclassOf from '../../common/utils/subclassOf';
import Stream from '../../common/utils/Stream';
import Component from '../../common/Component';
import extractText from '../../common/utils/extractText';
import type EditorDriverInterface from '../../common/utils/EditorDriverInterface';
import type ComposerBody from '../components/ComposerBody';
import type Discussion from '../../common/models/Discussion';

/**
 * The height, in pixels, up to which a window has little room for the composer.
 */
const SHORT_SCREEN_HEIGHT = 500;

class ComposerState {
  static Position = {
    HIDDEN: 'hidden',
    NORMAL: 'normal',
    MINIMIZED: 'minimized',
    FULLSCREEN: 'fullScreen',
  };

  /**
   * The composer's current position.
   */
  position = ComposerState.Position.HIDDEN;

  /**
   * Whether the composer went full screen only because the screen is short,
   * so it docks again when the screen is no longer short.
   */
  protected fullScreenForShortScreen = false;

  /**
   * Whether the screen was short when it last changed shape. A soft keyboard
   * shrinking the window mustn't make a tall screen count as short.
   */
  protected shortScreen?: boolean;

  /**
   * The composer's intended height, which can be modified by the user
   * (by dragging the composer handle).
   */
  height: number | null = null;

  /**
   * The dynamic component being shown inside the composer.
   */
  body: any = { attrs: {} };

  /**
   * A reference to the text editor that allows text manipulation.
   */
  editor: EditorDriverInterface | null = null;

  /**
   * Promise that resolves once the text editor has been built and assigned.
   * Reset each time a new composer body is loaded via `load()`.
   */
  protected _editorReadyPromise!: Promise<void>;
  protected _resolveEditorReady!: () => void;

  /**
   * Returns a promise that resolves when the text editor is ready.
   * Resolves immediately if the editor is already available.
   */
  editorReady(): Promise<void> {
    if (this.editor) return Promise.resolve();
    return this._editorReadyPromise;
  }

  /**
   * Resolve the editorReady promise. Called by the Composer component once
   * the TextEditor has been built and `composer.editor` is set.
   */
  resolveEditorReady(): void {
    this._resolveEditorReady?.();
  }

  /**
   * If the composer was loaded and mounted.
   */
  mounted: boolean = false;

  protected keyboardHolder?: HTMLInputElement;

  protected onExit: { callback: () => boolean; message: string } | null = null;

  // Shared, so Escape held down in the editor asks once rather than stacking dialogs.
  protected pendingExitConfirmation: Promise<boolean> | null = null;

  /**
   * Fields of the composer.
   */
  public fields!: Record<string, Stream<any>> & { content: Stream<string> };

  constructor() {
    this.clear();
  }

  /**
   * Load a content component into the composer.
   *
   */
  async load(componentClass: () => Promise<any & { default: ComposerBody }> | ComposerBody, attrs: object) {
    // Before the first await, which ends the tap.
    if (!this.needsExitConfirmation()) this.holdKeyboard();

    if (!(componentClass.prototype instanceof Component)) {
      try {
        componentClass = (await componentClass()).default;
      } catch (error) {
        this.releaseKeyboard();
        throw error;
      }
    }

    const body = { componentClass, attrs };

    // Without an await when nothing would be lost: callers may `show()` right after `load()`.
    if (this.needsExitConfirmation() && !(await this.confirmExit())) return;

    // If we load a similar component into the composer, then Mithril will be
    // able to diff the old/new contents and some DOM-related state from the
    // old composer will remain. To prevent this from happening, we clear the
    // component and force a redraw, so that the new component will be working
    // on a blank slate.
    if (this.isVisible()) {
      this.clear();
      m.redraw.sync();
    }

    // Reset the editor-ready promise for the new body being loaded.
    // If the editor is already assigned (e.g. reusing an open composer
    // without a full rebuild), resolve immediately.
    this._editorReadyPromise = new Promise<void>((resolve) => {
      this._resolveEditorReady = resolve;
    });
    if (this.editor) {
      this._resolveEditorReady();
    }

    this.body = body;

    return componentClass;
  }

  /**
   * Clear the composer's content component.
   */
  clear() {
    this.position = ComposerState.Position.HIDDEN;
    this.body = { attrs: {} };
    this.onExit = null;

    this.fields = {
      content: Stream(''),
    };

    if (this.editor) {
      this.editor.destroy();
    }
    this.editor = null;
  }

  /**
   * Show the composer.
   */
  async show() {
    if (this.position === ComposerState.Position.MINIMIZED) this.holdKeyboard();

    if (!this.mounted) {
      try {
        const Composer = (await import('../components/Composer')).default;
        m.mount(document.getElementById('composer')!, { view: () => <Composer state={this} /> });
      } catch (error) {
        this.releaseKeyboard();
        throw error;
      }
      this.mounted = true;
    }

    if (this.position === ComposerState.Position.NORMAL || this.position === ComposerState.Position.FULLSCREEN) return;

    // At its usual height, a docked composer would leave a short screen's page almost no room.
    this.position = this.isShortScreen() ? ComposerState.Position.FULLSCREEN : ComposerState.Position.NORMAL;
    this.fullScreenForShortScreen = this.position === ComposerState.Position.FULLSCREEN;
    m.redraw.sync();

    // Sleep for a short time to allow the composer to render before subsequent actions.
    await new Promise((resolve) => setTimeout(resolve, 80));
  }

  /**
   * Close the composer.
   */
  hide() {
    this.releaseKeyboard();
    this.clear();
    m.redraw();
  }

  /**
   * Bring up the soft keyboard on iOS while the composer opens.
   *
   * iOS opens it only for a field focused during the tap itself, and the
   * composer's own fields come later: they load on demand and slide in. Once
   * open, it stays when the focus moves on to them from another field.
   */
  holdKeyboard(): void {
    if (this.keyboardHolder || !this.keyboardNeedsTap()) return;

    const holder = document.createElement('input');
    holder.className = 'Composer-keyboardHolder';
    holder.autocomplete = 'off';
    holder.setAttribute('aria-label', extractText(app.translator.trans('core.lib.loading_indicator.accessible_label')));
    holder.addEventListener('blur', () => {
      this.releaseKeyboard();
      if (holder.value) this.insertEarlyTyping(holder.value);
    });

    this.keyboardHolder = holder;
    document.body.appendChild(holder);
    holder.focus({ preventScroll: true });
  }

  /**
   * Remove the field `holdKeyboard()` added. The keyboard closes with it,
   * unless the focus has moved on to another field.
   */
  releaseKeyboard(): void {
    const holder = this.keyboardHolder;

    // Removing it can fire its `blur` event.
    this.keyboardHolder = undefined;
    holder?.remove();
  }

  /**
   * Pass on what the user typed before the composer's own field was ready.
   */
  protected insertEarlyTyping(text: string): void {
    // The next field has the focus only after the `blur` event.
    setTimeout(() => {
      // Unlike setting the value, this works in any editor and fires its input events.
      if (document.activeElement?.closest('.Composer')) document.execCommand('insertText', false, text);
    });
  }

  /**
   * Whether the browser ignores a field focused after the tap when it comes to
   * the keyboard. All of them on iOS do, and only they support this property.
   */
  protected keyboardNeedsTap(): boolean {
    return typeof CSS !== 'undefined' && !!CSS.supports?.('-webkit-touch-callout', 'none');
  }

  /**
   * Confirm with the user so they don't lose their content, then close the
   * composer.
   */
  close(): Promise<void> {
    // Callers may rely on the composer being hidden as soon as this returns.
    if (!this.needsExitConfirmation()) {
      this.hide();
      return Promise.resolve();
    }

    const body = this.body;

    return this.confirmExit().then((confirmed) => {
      // A `load()` waiting on the same answer may already have replaced the body.
      if (confirmed && this.body === body) this.hide();
    });
  }

  /**
   * Minimize the composer. Has no effect if the composer is hidden.
   */
  minimize() {
    if (!this.isVisible()) return;

    this.position = ComposerState.Position.MINIMIZED;
    this.fullScreenForShortScreen = false;
    m.redraw();
  }

  /**
   * Take the composer into fullscreen mode. Has no effect if the composer is
   * hidden.
   */
  fullScreen() {
    if (!this.isVisible()) return;

    this.position = ComposerState.Position.FULLSCREEN;
    this.fullScreenForShortScreen = false;
    m.redraw();
  }

  /**
   * Exit fullscreen mode.
   */
  exitFullScreen() {
    if (this.position !== ComposerState.Position.FULLSCREEN) return;

    this.position = ComposerState.Position.NORMAL;
    this.fullScreenForShortScreen = false;
    m.redraw();
  }

  /**
   * Determine whether the body matches the given component class and data.
   *
   * @param type The component class to check against. Subclasses are accepted as well.
   * @param data
   */
  bodyMatches(type: object | string, data: any = {}): boolean {
    if (typeof type === 'string') {
      const [namespace, id] = flarum.reg.namespaceAndIdFromPath(type);

      type = flarum.reg.checkModule(namespace, id);

      if (!type) return false;
    }

    // Fail early when the body is of a different type
    if (!subclassOf(this.body.componentClass, type)) return false;

    // Now that the type is known to be correct, we loop through the provided
    // data to see whether it matches the data in the attributes for the body.
    return Object.keys(data).every((key) => this.body.attrs[key] === data[key]);
  }

  /**
   * Determine whether or not the Composer is visible.
   *
   * True when the composer is displayed on the screen and has a body component.
   * It could be open in "normal" or full-screen mode, or even minimized.
   *
   * @returns {boolean}
   */
  isVisible() {
    return this.position !== ComposerState.Position.HIDDEN;
  }

  /**
   * Determine whether or not the Composer is covering the screen.
   *
   * This will be true if the Composer is in full-screen mode on desktop,
   * or if we are on a mobile device, where we always consider the composer as full-screen..
   *
   * @return {boolean}
   */
  isFullScreen() {
    return this.position === ComposerState.Position.FULLSCREEN || app.screen() === 'phone';
  }

  /**
   * Whether the composer is open over the whole screen, rather than docked,
   * minimized or hidden.
   */
  coversScreen(): boolean {
    return this.position === ComposerState.Position.FULLSCREEN || (this.position === ComposerState.Position.NORMAL && app.screen() === 'phone');
  }

  /**
   * Whether the page behind the composer stays still, as on a phone or a short
   * screen, where nothing of it shows.
   */
  locksPage(): boolean {
    return this.coversScreen() && (app.screen() === 'phone' || this.isShortScreen());
  }

  /**
   * Whether the composer's fields are in view as it opens, so that focusing one
   * needs no scrolling. A docked composer may have to move above the soft
   * keyboard, a small phone or one held sideways may not have room for the
   * editor, and a zoomed page may show another part of the composer.
   *
   * With the soft keyboard up, iOS scrolls the page to center the focused field
   * even if it's in view, and at the page's end that pushes a composer that
   * covers the screen partly off it.
   */
  editorInView(): boolean {
    const zoomed = (window.visualViewport?.scale ?? 1) > 1;

    return this.coversScreen() && window.innerHeight > SHORT_SCREEN_HEIGHT && !this.isCompact() && !zoomed;
  }

  /**
   * Whether the composer covers a screen with too little of it visible for the
   * usual spacing, as on a phone held sideways with its soft keyboard up.
   */
  isCompact(): boolean {
    return this.coversScreen() && this.visibleHeight() < 250;
  }

  /**
   * The height of the screen that a soft keyboard leaves visible. Browsers
   * shrink only the visual viewport for it, not the window.
   */
  protected visibleHeight(): number {
    const viewport = window.visualViewport;

    // Zooming in shrinks the visual viewport too, but the composer should stay the size it was.
    return viewport ? Math.round(viewport.height * viewport.scale) : $(window).height()!;
  }

  /**
   * Whether the screen is wider than a phone's but too short for the page and
   * a docked composer to share it, as on a phone held sideways.
   */
  isShortScreen(): boolean {
    return this.shortScreen ?? this.measureShortScreen();
  }

  protected measureShortScreen(): boolean {
    return app.screen() !== 'phone' && window.innerHeight <= SHORT_SCREEN_HEIGHT;
  }

  /**
   * Fit the composer's position to a screen that has changed shape, as when
   * the device is rotated.
   */
  screenChanged() {
    const wasShort = this.isShortScreen();
    this.shortScreen = this.measureShortScreen();

    // Only on becoming short, so a user who left full screen isn't sent back while resizing a short window.
    if (this.position === ComposerState.Position.NORMAL && this.shortScreen && !wasShort) {
      this.fullScreen();
      this.fullScreenForShortScreen = true;
    } else if (
      this.position === ComposerState.Position.FULLSCREEN &&
      (app.screen() === 'phone' || (this.fullScreenForShortScreen && !this.isShortScreen()))
    ) {
      // A phone's styles hide the control to exit full screen, and its composer covers the page already.
      this.exitFullScreen();
    }
  }

  /**
   * Check whether or not the user is currently composing a reply to a
   * discussion.
   *
   * @param {import('../../common/models/Discussion').default} discussion
   * @return {boolean}
   */
  composingReplyTo(discussion: Discussion) {
    return this.isVisible() && this.bodyMatches('flarum/forum/components/ReplyComposer', { discussion });
  }

  /**
   * Ask the user whether to discard their content, when closing the composer
   * would lose it.
   *
   * @return Whether the composer may close.
   */
  confirmExit(): Promise<boolean> {
    if (!this.needsExitConfirmation()) return Promise.resolve(true);

    return (this.pendingExitConfirmation ??= app
      .confirm({
        message: this.exitConfirmationMessage(),
        confirmText: app.translator.trans('core.forum.composer.discard_button'),
        cancelText: app.translator.trans('core.forum.composer.keep_writing_button'),
        danger: true,
      })
      .finally(() => (this.pendingExitConfirmation = null)));
  }

  /**
   * Whether `confirmExit()` is waiting for the user's answer. `app.confirm()` doesn't
   * block timers, so timed work such as autosaving can check this to wait for it.
   */
  isConfirmingExit(): boolean {
    return this.pendingExitConfirmation !== null;
  }

  /**
   * Whether closing the composer would lose the user's content: by default, what
   * the `preventClosingWhen()` callback returns. Override it when the content is
   * kept elsewhere, such as in a saved draft. `ComposerBody` also asks it before
   * the browser leaves the page.
   */
  hasUnsavedChanges(): boolean {
    return !!this.onExit?.callback();
  }

  /**
   * Whether to ask the user before closing the composer or replacing its body.
   * `load()`, `close()` and `confirmExit()` all check it; leaving the page doesn't.
   */
  needsExitConfirmation(): boolean {
    return this.isVisible() && this.hasUnsavedChanges();
  }

  /**
   * The message `confirmExit()` asks with: by default, the one given to `preventClosingWhen()`.
   */
  exitConfirmationMessage(): Mithril.Children {
    return this.onExit?.message;
  }

  /**
   * Confirm with the user that they want to close the composer and lose their
   * content.
   *
   * @deprecated Use `confirmExit()`, which asks in a Flarum dialog rather than the browser's.
   *
   * @return Whether or not the exit was cancelled.
   */
  preventExit(): boolean | void {
    if (!this.isVisible()) return;

    if (!this.onExit) return;

    if (this.onExit.callback()) {
      return !confirm(this.onExit.message);
    }
  }

  /**
   * Configure when / what to ask the user before closing the composer.
   *
   * The provided callback will be used to determine whether asking for
   * confirmation is necessary. If the callback returns true at the time of
   * closing, the provided text will be shown with `app.confirm()`.
   */
  preventClosingWhen(callback: () => boolean, message: string) {
    this.onExit = { callback, message };
  }

  /**
   * Minimum height of the Composer.
   * @returns {number}
   */
  minimumHeight() {
    return this.isShortScreen() ? Math.min(150, this.availableHeight() / 2) : 200;
  }

  /**
   * Maximum height of the Composer.
   */
  maximumHeight(): number {
    const available = this.availableHeight();

    // On a short screen, the page keeps as much room below the header as the composer's minimum.
    return this.isShortScreen() ? available - this.minimumHeight() : available;
  }

  protected availableHeight(): number {
    return $(window).height()! - $('#header').outerHeight()!;
  }

  /**
   * Computed the composer's current height, based on the intended height, and
   * the composer's current state. This will be applied to the composer
   * content's DOM element.
   */
  computedHeight(): number | string {
    // If the composer is minimized, then we don't want to set a height; we'll
    // let the CSS decide how high it is.
    if (this.position === ComposerState.Position.MINIMIZED) {
      return '';
    } else if (this.coversScreen()) {
      return this.visibleHeight();
    }

    // Otherwise, if it's normal or hidden, then we use the intended height.
    // We don't let the composer get too small or too big, though.
    return Math.max(this.minimumHeight(), Math.min(this.height || 0, this.maximumHeight()));
  }
}

export default ComposerState;
