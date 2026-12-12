import app from '../../forum/app';
import Component from '../../common/Component';
import ItemList from '../../common/utils/ItemList';
import ComposerButton from './ComposerButton';
import listItems from '../../common/helpers/listItems';
import classList from '../../common/utils/classList';
import ComposerState from '../states/ComposerState';

/**
 * The `Composer` component displays the composer. It can be loaded with a
 * content component with `load` and then its position/state can be altered with
 * `show`, `hide`, `close`, `minimize`, `fullScreen`, and `exitFullScreen`.
 */
export default class Composer extends Component {
  oninit(vnode) {
    super.oninit(vnode);

    /**
     * The composer's "state".
     *
     * @type {ComposerState}
     */
    this.state = this.attrs.state;

    /**
     * Whether or not the composer currently has focus.
     *
     * @type {Boolean}
     */
    this.active = false;

    // Store the initial position so that we can trigger animations correctly.
    this.prevPosition = this.state.position;

    this.textEditorBuilt = false;
  }

  view() {
    const body = this.state.body;
    const classes = {
      normal: this.state.position === ComposerState.Position.NORMAL,
      minimized: this.state.position === ComposerState.Position.MINIMIZED,
      fullScreen: this.state.position === ComposerState.Position.FULLSCREEN,
      active: this.active,
      visible: this.state.isVisible(),
    };

    // Set up a handler so that clicks on the content will show the composer.
    const showIfMinimized = this.state.position === ComposerState.Position.MINIMIZED ? this.state.show.bind(this.state) : undefined;

    const ComposerBody = body.componentClass;

    return (
      <div className={'Composer ' + classList(classes)}>
        <div className="Composer-handle" oncreate={this.configHandle.bind(this)} />
        <ul className="Composer-controls">{listItems(this.controlItems().toArray())}</ul>
        <div className="Composer-content" onclick={showIfMinimized}>
          {ComposerBody && (
            <ComposerBody {...body.attrs} composer={this.state} disabled={classes.minimized} onTextEditorBuilt={this.onTextEditorBuilt.bind(this)} />
          )}
        </div>
      </div>
    );
  }

  onupdate(vnode) {
    super.onupdate(vnode);

    if (this.textEditorBuilt) {
      this.updateContainer();
    }
  }

  onTextEditorBuilt() {
    this.state.resolveEditorReady();
    this.updateContainer();
    this.textEditorBuilt = true;
  }

  updateContainer() {
    if (this.state.position === this.prevPosition) {
      // Set the height of the Composer element and its contents on each redraw,
      // so that they do not lose it if their DOM elements are recreated.
      this.updateHeight();
    } else {
      this.animatePositionChange();

      this.prevPosition = this.state.position;
    }
  }

  oncreate(vnode) {
    super.oncreate(vnode);

    this.initializeHeight();
    this.$().hide().css('bottom', -this.state.computedHeight());

    // Whenever any of the inputs inside the composer are have focus, we want to
    // add a class to the composer to draw attention to it.
    this.$().on('focus blur', ':input,.TextEditor-editorContainer', (e) => {
      this.active = e.type === 'focusin';
      m.redraw();
    });

    // When the escape key is pressed on any inputs, close the composer.
    this.$().on('keydown', ':input,.TextEditor-editorContainer', 'esc', () => this.state.close());

    this.handlers = {};

    $(window)
      .on('resize', (this.handlers.onresize = this.onresize.bind(this)))
      .resize();

    $(document)
      .on('pointermove', (this.handlers.onmousemove = this.onmousemove.bind(this)))
      .on('pointerup pointercancel', (this.handlers.onmouseup = this.onmouseup.bind(this)));
  }

  onremove(vnode) {
    super.onremove(vnode);

    $(window).off('resize', this.handlers.onresize);

    $(document).off('pointermove', this.handlers.onmousemove).off('pointerup pointercancel', this.handlers.onmouseup);
  }

  onresize() {
    // A soft keyboard only ever shrinks the height, so a window that only got shorter isn't taken as a new screen shape.
    if (window.innerWidth !== this.lastWidth || window.innerHeight > this.lastHeight) {
      this.screenChanged();
    }

    this.lastWidth = window.innerWidth;
    this.updateHeight();

    if (this.state.isVisible()) this.updateBodyPadding();
  }

  screenChanged() {
    const position = this.state.position;
    const wasPhone = this.wasPhone;
    const wasShort = this.state.isShortScreen();

    this.state.screenChanged();
    this.lastHeight = window.innerHeight;
    this.wasPhone = app.screen() === 'phone';

    if (this.state.position !== position) {
      // Rotating the device shouldn't move focus, or bring up the soft keyboard.
      this.screenTransition = true;
      m.redraw.sync();
      this.screenTransition = false;
    } else if (wasPhone !== undefined && wasPhone !== this.wasPhone && this.state.position === ComposerState.Position.NORMAL) {
      if (this.wasPhone) {
        this.show(false);
      } else {
        this.hideBackdrop();
        this.$().css('top', '');
      }
    } else if (this.state.isShortScreen() !== wasShort) {
      // The full-screen controls depend on it.
      m.redraw();
    }
  }

  /**
   * Add the necessary event handlers to the composer's handle so that it can
   * be used to resize the composer.
   */
  configHandle(vnode) {
    const composer = this;

    $(vnode.dom)
      .css('cursor', 'row-resize')
      // Browsers that still send `mousedown` after a cancelled `pointerdown` mustn't select text or take focus from the editor.
      .on('dragstart mousedown pointerdown', (e) => e.preventDefault())
      .on('pointerdown', function (e) {
        if (e.button !== 0) return;

        composer.pointerId = e.pointerId;
        composer.mouseStart = e.clientY;
        composer.heightStart = composer.$().height();
        composer.handle = $(this);
        $('body').css('cursor', 'row-resize');
      });
  }

  /**
   * Resize the composer according to pointer movement: mouse, touch or pen.
   *
   * @param {MouseEvent} e
   */
  onmousemove(e) {
    if (!this.handle || !this.isDragPointer(e)) return;

    // `pointerup` waits for every mouse button: end the drag when the one that started it is released.
    if (e.pointerId !== undefined && !(e.buttons & 1)) return this.onmouseup();

    const deltaPixels = this.mouseStart - e.clientY;
    this.changeHeight(this.heightStart + deltaPixels);

    // Update the body's padding-bottom so that no content on the page will ever
    // get permanently hidden behind the composer. If the user is already
    // scrolled to the bottom of the page, then we will keep them scrolled to
    // the bottom after the padding has been updated.
    const scrollTop = $(window).scrollTop();
    const anchorToBottom = scrollTop > 0 && scrollTop + $(window).height() >= $(document).height();
    this.updateBodyPadding(anchorToBottom);
  }

  /**
   * Finish resizing the composer when the pointer is released, or the
   * browser cancels it.
   *
   * @param {MouseEvent} [e]
   */
  onmouseup(e) {
    if (!this.handle || !this.isDragPointer(e)) return;

    this.handle = null;
    this.pointerId = undefined;
    $('body').css('cursor', '');
  }

  /**
   * Another finger, or a mouse on a touch screen laptop, mustn't move or end the drag.
   * Calls without a pointer event, as from extensions, always count.
   */
  isDragPointer(e) {
    return e?.pointerId === undefined || this.pointerId === undefined || e.pointerId === this.pointerId;
  }

  /**
   * Draw focus to the first focusable content element (the text editor).
   */
  focus() {
    this.$(this.attrs.state.body.componentClass.focusOnSelector?.() || '.Composer-content :input:enabled:visible, .TextEditor-editor')
      .first()
      .focus();
  }

  /**
   * Update the DOM to reflect the composer's current height. This involves
   * setting the height of the composer's root element, and adjusting the height
   * of any flexible elements inside the composer's body.
   */
  updateHeight() {
    const height = this.state.computedHeight();
    const $flexible = this.$('.Composer-flexible');

    this.$().height(height);

    if ($flexible.length) {
      const headerHeight = $flexible.offset().top - this.$().offset().top;
      const paddingBottom = parseInt($flexible.css('padding-bottom'), 10);
      const footerHeight = this.$('.Composer-footer').outerHeight(true);

      $flexible.height(this.$().outerHeight() - headerHeight - paddingBottom - footerHeight);
    }
  }

  /**
   * Update the amount of padding-bottom on the body so that the page's
   * content will still be visible above the composer when the page is
   * scrolled right to the bottom.
   */
  updateBodyPadding() {
    const visible =
      this.state.position !== ComposerState.Position.HIDDEN && this.state.position !== ComposerState.Position.MINIMIZED && app.screen() !== 'phone';

    const paddingBottom = visible ? this.state.computedHeight() - parseInt($('#app').css('padding-bottom'), 10) : 0;

    $('#content').css({ paddingBottom });
  }

  /**
   * Trigger the right animation depending on the desired new position.
   */
  animatePositionChange() {
    const focus = !this.screenTransition;

    // The handle only shows while the composer is docked.
    this.onmouseup();

    if (this.prevPosition === ComposerState.Position.FULLSCREEN && this.state.position === ComposerState.Position.NORMAL) {
      // The phone layout needs its backdrop and position from `show()`.
      if (app.screen() === 'phone') return this.show(focus);

      // The slide-in from `show()` would keep writing the full-screen height.
      this.$().stop(true);
      this.updateHeight();
      this.updateBodyPadding();
      if (focus) this.focus();
      return;
    }

    switch (this.state.position) {
      case ComposerState.Position.HIDDEN:
        return this.hide();
      case ComposerState.Position.MINIMIZED:
        return this.minimize();
      case ComposerState.Position.FULLSCREEN:
        // An inline `top` left by the phone layout would push the fixed composer down the screen.
        this.$().css('top', '');

        // A hidden or minimized composer must be revealed before it can be focused.
        if (this.prevPosition === ComposerState.Position.HIDDEN || this.prevPosition === ComposerState.Position.MINIMIZED) {
          return this.show(focus);
        }

        this.updateHeight();
        if (focus) this.focus();
        return;
      case ComposerState.Position.NORMAL:
        return this.show(focus);
    }
  }

  /**
   * Animate the Composer into the new position by changing the height.
   */
  animateHeightChange() {
    const $composer = this.$().stop(true);
    const oldHeight = $composer.outerHeight();
    const scrollTop = $(window).scrollTop();

    $composer.show();
    this.updateHeight();

    const newHeight = $composer.outerHeight();

    if (this.prevPosition === ComposerState.Position.HIDDEN) {
      $composer.css({ bottom: -newHeight, height: newHeight });
    } else {
      $composer.css({ height: oldHeight });
    }

    const animation = $composer.animate({ bottom: 0, height: newHeight }, 'fast').promise();

    this.updateBodyPadding();
    $(window).scrollTop(scrollTop);
    return animation;
  }

  /**
   * Show the Composer backdrop.
   */
  showBackdrop() {
    this.hideBackdrop();
    this.$backdrop = $('<div/>').addClass('composer-backdrop').appendTo('body');
  }

  /**
   * Hide the Composer backdrop.
   */
  hideBackdrop() {
    if (this.$backdrop) this.$backdrop.remove();
  }

  /**
   * Animate the composer sliding up from the bottom to take its normal height,
   * or bring it up full screen.
   *
   * @private
   */
  show(focus = true) {
    this.animateHeightChange().then(() => focus && this.focus());

    if (app.screen() === 'phone') {
      // On safari fixed position doesn't properly work on mobile,
      // So we use absolute and set the top value.
      // https://github.com/flarum/core/issues/2652

      // Due to another safari bug, `scrollTop` is unreliable when
      // at the very bottom of the page AND opening the composer.
      // So we fallback to a calculated version of scrollTop.
      // https://github.com/flarum/core/issues/2683
      const scrollElement = document.documentElement;
      const topOfViewport = Math.min(scrollElement.scrollTop, scrollElement.scrollHeight - scrollElement.clientHeight);
      this.$().css('top', $('.App').is('.mobile-safari') ? topOfViewport : 0);
      this.showBackdrop();
    } else {
      this.$().css('top', '');
    }
  }

  /**
   * Animate closing the composer.
   *
   * @private
   */
  hide() {
    const $composer = this.$();

    // Animate the composer sliding down off the bottom edge of the viewport.
    // Only when the animation is completed, update other elements on the page.
    $composer.stop(true).animate({ bottom: -$composer.height() }, 'fast', () => {
      $composer.hide();
      this.hideBackdrop();
      this.updateBodyPadding();
    });
  }

  /**
   * Shrink the composer until only its title is visible.
   *
   * @private
   */
  minimize() {
    this.animateHeightChange();

    this.$().css('top', 'auto');
    this.hideBackdrop();

    // The minimize control is gone now: keep focus on the composer's controls.
    if (this.focusRestoreControl) {
      this.focusRestoreControl = false;
      this.$('.Composer-controls .item-restore button').focus();
    }
  }

  /**
   * Build an item list for the composer's controls.
   *
   * @return {ItemList<import('mithril').Children>}
   */
  controlItems() {
    const items = new ItemList();
    const fullScreen = this.state.position === ComposerState.Position.FULLSCREEN;
    const minimized = this.state.position === ComposerState.Position.MINIMIZED;

    // A short screen goes full screen unasked, so it keeps the one-tap way out that phones have.
    const canLeave = !fullScreen || this.state.isShortScreen();

    if (canLeave && !minimized) {
      items.add(
        'minimize',
        <ComposerButton
          icon={classList('fas minimize', {
            'fa-minus': app.screen() !== 'phone',
            'fa-times': app.screen() === 'phone',
          })}
          title={app.translator.trans('core.forum.composer.minimize_tooltip')}
          aria-label={app.translator.trans('core.forum.composer.minimize_tooltip')}
          onclick={() => {
            this.focusRestoreControl = true;
            this.state.minimize();
          }}
          itemClassName="App-backControl"
        />
      );
    }

    if (fullScreen) {
      items.add(
        'exitFullScreen',
        <ComposerButton
          icon="fas fa-compress"
          title={app.translator.trans('core.forum.composer.exit_full_screen_tooltip')}
          aria-label={app.translator.trans('core.forum.composer.exit_full_screen_tooltip')}
          onclick={this.state.exitFullScreen.bind(this.state)}
        />
      );
    } else if (!minimized) {
      items.add(
        'fullScreen',
        <ComposerButton
          icon="fas fa-expand"
          title={app.translator.trans('core.forum.composer.full_screen_tooltip')}
          aria-label={app.translator.trans('core.forum.composer.full_screen_tooltip')}
          onclick={this.state.fullScreen.bind(this.state)}
        />
      );
    }

    if (minimized) {
      items.add(
        'restore',
        <ComposerButton
          icon="fas fa-chevron-up"
          title={app.translator.trans('core.forum.composer.restore_tooltip')}
          aria-label={app.translator.trans('core.forum.composer.restore_tooltip')}
          onclick={this.state.show.bind(this.state)}
        />
      );
    }

    if (canLeave) {
      items.add(
        'close',
        <ComposerButton
          icon="fas fa-times"
          title={app.translator.trans('core.forum.composer.close_tooltip')}
          aria-label={app.translator.trans('core.forum.composer.close_tooltip')}
          onclick={this.state.close.bind(this.state)}
        />
      );
    }

    return items;
  }

  /**
   * Initialize default Composer height.
   */
  initializeHeight() {
    try {
      this.state.height = localStorage.getItem('composerHeight');
    } catch (e) {
      // The browser blocks storage.
    }

    if (!this.state.height) {
      this.state.height = this.defaultHeight();
    }
  }

  /**
   * Default height of the Composer in case none is saved.
   * @returns {number}
   */
  defaultHeight() {
    return this.$().height();
  }

  /**
   * Save a new Composer height and update the DOM.
   * @param {number} height
   */
  changeHeight(height) {
    this.state.height = height;
    this.updateHeight();

    try {
      localStorage.setItem('composerHeight', this.state.height);
    } catch (e) {
      // The browser blocks storage: the height is kept until the page is left.
    }
  }
}
