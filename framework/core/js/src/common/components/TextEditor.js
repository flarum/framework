import app from '../../common/app';

import Component from '../Component';
import ItemList from '../utils/ItemList';
import listItems from '../helpers/listItems';
import Button from './Button';

import BasicEditorDriver from '../utils/BasicEditorDriver';
import Tooltip from './Tooltip';
import LoadingIndicator from './LoadingIndicator';

/**
 * The `TextEditor` component displays a textarea with controls, including a
 * submit button.
 *
 * ### Attrs
 *
 * - `composer`
 * - `submitLabel`
 * - `value`
 * - `placeholder`
 * - `disabled`
 * - `preview`
 * - `onTextEditorBuilt`
 */
export default class TextEditor extends Component {
  oninit(vnode) {
    super.oninit(vnode);

    /**
     * The value of the editor.
     *
     * @type {String}
     */
    this.value = this.attrs.value || '';

    /**
     * Whether the editor is disabled.
     */
    this.disabled = !!this.attrs.disabled;

    /**
     * Whether the editor is loading.
     */
    this.loading = true;

    /**
     * Async operations to complete before the editor is ready.
     */
    this._loaders = [];

    /**
     * Where each dropdown was last placed.
     *
     * @type {Map<HTMLElement, [start: number, end: number, minHeight: number]>}
     */
    this.placedDropdowns = new Map();
  }

  view() {
    return (
      <div className="TextEditor">
        {this.loading ? (
          <LoadingIndicator />
        ) : (
          <>
            <div className="TextEditor-editorContainer"></div>

            <ul className="TextEditor-controls Composer-footer">
              {listItems(this.controlItems().toArray())}
              <li className="TextEditor-toolbar">{this.toolbarItems().toArray()}</li>
            </ul>
          </>
        )}
      </div>
    );
  }

  oncreate(vnode) {
    super.oncreate(vnode);

    this._load().then(
      () => {
        // The composer can be closed, or the page left, while the editor loads,
        // and then there's nothing on the page to build it into.
        if (this.element?.isConnected) this.onbuild();
      },
      (error) => {
        this.attrs.composer.releaseKeyboard?.();
        throw error;
      }
    );

    // The composer resizes the editor first, on the same event.
    this.onviewportresize = () => requestAnimationFrame(() => this.repositionDropdowns());
    window.visualViewport?.addEventListener('resize', this.onviewportresize);
  }

  onremove(vnode) {
    super.onremove(vnode);

    window.visualViewport?.removeEventListener('resize', this.onviewportresize);
    this.placedDropdowns.clear();
  }

  onbuild() {
    this.attrs.composer.editor = this.buildEditor(this.$('.TextEditor-editorContainer')[0]);
    this.attrs.onTextEditorBuilt?.();
  }

  onupdate(vnode) {
    super.onupdate(vnode);

    const newDisabled = !!this.attrs.disabled;

    if (this.disabled !== newDisabled) {
      this.disabled = newDisabled;
      this.attrs.composer.editor.disabled(newDisabled);
    }
  }

  _load() {
    return Promise.all(this._loaders.map((loader) => loader())).then(() => {
      this.loading = false;
      // Synchronous redraw so the editor container is in the DOM before
      // `onbuild` runs. Mithril's regular `m.redraw()` queues for the next
      // frame, which previously raced against a 50ms setTimeout and could
      // leave `this.$('.TextEditor-editorContainer')[0]` undefined on slow
      // first loads. See flarum/framework#4612.
      m.redraw.sync();
    });
  }

  /**
   * @returns {import('../utils/EditorDriverInterface').EditorDriverParams}
   */
  buildEditorParams() {
    return {
      classNames: ['FormControl', 'Composer-flexible', 'TextEditor-editor'],
      disabled: this.disabled,
      placeholder: this.attrs.placeholder || '',
      value: this.value,
      oninput: this.oninput.bind(this),
      inputListeners: [],
      onsubmit: () => {
        this.onsubmit();
        m.redraw();
      },
      preventScroll: () => !!this.attrs.composer.focusesInPlace?.(),
    };
  }

  buildEditor(dom) {
    return new BasicEditorDriver(dom, this.buildEditorParams());
  }

  /**
   * Show a dropdown beside the text it's about, such as what it completes.
   *
   * The dropdown must be inside the editor's container and able to scroll. It's
   * placed again when a soft keyboard resizes the editor, until it's hidden.
   *
   * @param {HTMLElement} dropdown
   * @param {number} start Where the text starts in the editor.
   * @param {number} end Where the text ends in the editor.
   * @param {number} minHeight The least height worth shrinking the dropdown to.
   */
  placeDropdown(dropdown, start, end, minHeight = 90) {
    this.placedDropdowns.set(dropdown, [start, end, minHeight]);

    const { composer } = this.attrs;
    const $dropdown = $(dropdown).show();
    const scrollTop = $dropdown.scrollTop();
    $dropdown.css({ left: 0, right: 'auto', top: 0, maxHeight: '' });

    const $parent = $dropdown.offsetParent();
    const parentTop = $parent.offset().top;
    const editorHeight = $parent.height();
    const coordinates = composer.editor.getCaretCoordinates(start);
    // A soft keyboard can shrink the editor to above the caret, which is then scrolled into view on the last line.
    const lastLine = Math.max(0, editorHeight - 20);
    const caretTop = Math.min(coordinates.top, lastLine);
    const width = $dropdown.outerWidth();
    let height = $dropdown.outerHeight();
    let left = coordinates.left;
    let top = Math.min(composer.editor.getCaretCoordinates(end).top, lastLine) + 15;
    let ceiling = $(document).scrollTop() - parentTop;

    const roomBelow = editorHeight - top;
    const roomWithin = (ceiling) => Math.floor(Math.max(caretTop - 15 - ceiling, roomBelow));
    const $content = $parent.closest('.Composer-content');

    // On mobile, keep the dropdown off the composer's header, and scroll it rather than cover what's being typed.
    if (composer.coversScreen?.() && $content.length) {
      const $header = $content.find('.ComposerBody-header');
      const contentTop = $content.offset().top - parentTop;
      const headerBottom = $header.length ? $header.offset().top + $header.outerHeight() - parentTop : contentTop;

      ceiling = Math.max(contentTop, headerBottom);
      if (roomWithin(ceiling) < minHeight) ceiling = contentTop;

      const limit = Math.max(minHeight, roomWithin(ceiling));
      if (height > limit) {
        height = limit;
        $dropdown.css('max-height', height);
      }
    }

    if (height > roomBelow) {
      const above = caretTop - height - 15;
      // When it fits on neither side, cover as little of the text as possible.
      top = above < ceiling && roomBelow > caretTop - 15 - ceiling ? editorHeight - height : above;
    }
    if (left + width > $parent.width()) {
      left = $parent.width() - width;
    }

    top = Math.max(ceiling, top);
    left = Math.max(-$parent.offset().left, left);

    $dropdown.css({ left, top }).scrollTop(scrollTop);
  }

  repositionDropdowns() {
    this.placedDropdowns.forEach((placement, dropdown) => {
      if (!$(dropdown).is(':visible')) this.placedDropdowns.delete(dropdown);
      // A minimized composer hides its collapsed editor with `visibility`, which `:visible` doesn't cover.
      else if ($(dropdown).css('visibility') !== 'hidden') this.placeDropdown(dropdown, ...placement);
    });
  }

  /**
   * Build an item list for the text editor controls.
   *
   * @return {ItemList<import('mithril').Children>}
   */
  controlItems() {
    const items = new ItemList();

    items.add(
      'submit',
      <Button
        icon="fas fa-paper-plane"
        className="Button Button--primary"
        itemClassName="App-primaryControl"
        aria-label={this.attrs.submitLabel}
        disabled={!!this.attrs.disabled}
        onclick={this.onsubmit.bind(this)}
      >
        {this.attrs.submitLabel}
      </Button>
    );

    if (this.attrs.preview) {
      items.add(
        'preview',
        <Tooltip text={app.translator.trans('core.forum.composer.preview_tooltip')}>
          <Button icon="far fa-eye" className="Button Button--icon" onclick={this.attrs.preview} />
        </Tooltip>
      );
    }

    return items;
  }

  /**
   * Build an item list for the toolbar controls.
   *
   * @return {ItemList<import('mithril').Children>}
   */
  toolbarItems() {
    return new ItemList();
  }

  /**
   * Handle input into the textarea.
   *
   * @param {string} value
   */
  oninput(value) {
    this.value = value;

    this.attrs.onchange(this.value);
  }

  /**
   * Handle the submit button being clicked.
   */
  onsubmit() {
    this.attrs.onsubmit(this.value);
  }
}
