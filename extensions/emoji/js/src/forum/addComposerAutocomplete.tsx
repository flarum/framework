import { extend } from 'flarum/common/extend';
import TextEditorButton from 'flarum/common/components/TextEditorButton';
import KeyboardNavigatable from 'flarum/common/utils/KeyboardNavigatable';
import Tooltip from 'flarum/common/components/Tooltip';
import AutocompleteReader from 'flarum/common/utils/AutocompleteReader';
import type EditorDriverInterface from 'flarum/common/utils/EditorDriverInterface';
import type ComposerState from 'flarum/forum/states/ComposerState';

import AutocompleteDropdown from './fragments/AutocompleteDropdown';
import getEmojiIconCode from './helpers/getEmojiIconCode';
import cdn from '../common/cdn';

interface EmojiTextEditor extends Record<string, any> {
  _loaders: Array<() => Promise<void>>;
  commonEmoji: string[];
  emojiDropdown: AutocompleteDropdown;
  navigator: KeyboardNavigatable;
  emojiStart: number | null;
  emojiDismissed: { value: string; starts: number[] } | null;
  value: string;
  textareaId: string;
  attrs: {
    composer: ComposerState & { editor: EditorDriverInterface };
  };
  $(selector?: string): JQuery;
}

export default function addComposerAutocomplete(): void {
  let emojiMap: Record<string, string[]> | null = null;

  extend('flarum/common/components/TextEditor', 'oninit', function (this: EmojiTextEditor) {
    this._loaders.push(async () => {
      await import('./emojiMap').then((m) => (emojiMap = m.default));
    });
    // prettier-ignore
    this.commonEmoji = [
      '😀', '😁', '😂', '😃', '😄', '😅', '😆', '😇', '😈', '😉', '😊', '😋', '😌', '😍', '😎', '😏', '😐️', '😑', '😒',
      '😓', '😔', '😕', '😖', '😗', '😘', '😙', '😚', '😛', '😜', '😝', '😞', '😟', '😠', '😡', '😢', '😣', '😤', '😥',
      '😦', '😧', '😨', '😩', '😪', '😫', '😬', '😭', '😮', '😮‍💨', '😯', '😰', '😱', '😲', '😳', '😴', '😵', '😵‍💫',
      '😶', '😶‍🌫️', '😷', '😸', '😹', '😺', '😻', '😼', '😽', '😾', '😿', '🙀', '🙁', '🙂', '🙃', '🙄',
    ];
  });

  extend('flarum/common/components/TextEditor', 'onbuild', function (this: EmojiTextEditor) {
    this.emojiDropdown = new AutocompleteDropdown();
    this.emojiStart = null;
    // Escape's keyup, clicks and caret keys re-run the input listeners, which would reopen the dropdown.
    this.emojiDismissed = null;
    const $editor = this.$('.TextEditor-editor').wrap('<div class="ComposerBody-emojiWrapper"></div>');

    this.navigator = new KeyboardNavigatable();
    this.navigator
      .when(() => this.emojiDropdown.active)
      .onUp(() => this.emojiDropdown.navigate(-1))
      .onDown(() => this.emojiDropdown.navigate(1))
      .onSelect(this.emojiDropdown.complete.bind(this.emojiDropdown))
      .onCancel(() => {
        if (this.emojiStart !== null) {
          if (this.emojiDismissed?.value !== this.value) this.emojiDismissed = { value: this.value, starts: [] };
          this.emojiDismissed.starts.push(this.emojiStart);
        }
        this.emojiStart = null;
        this.emojiDropdown.hide();
      })
      .bindTo($editor);

    $editor.after($('<div class="ComposerBody-emojiDropdownContainer"></div>'));
  });

  extend('flarum/common/components/TextEditor', 'buildEditorParams', function (this: EmojiTextEditor, params: { inputListeners: Array<() => void> }) {
    const emojiKeys = Object.keys(emojiMap!);
    const resolvedCdn = cdn();

    const autocompleteReader = new AutocompleteReader(':');

    params.inputListeners.push(() => {
      const selection = this.attrs.composer.editor.getSelectionRange();
      const cursor = selection[0];

      if (this.emojiDismissed?.value !== this.value) this.emojiDismissed = null;

      this.emojiDropdown.hide();
      this.emojiDropdown.active = false;
      this.emojiStart = null;

      if (selection[1] - cursor > 0) return;

      const lastChunk = this.attrs.composer.editor.getLastNChars(15);
      const autocompleting = autocompleteReader.check(lastChunk, cursor, /[a-z0-9]|\+|\-|_|\:/);

      if (autocompleting) {
        if (this.emojiDismissed?.starts.includes(autocompleting.absoluteStart)) return;

        const typed = autocompleting.typed;
        const emojiDropdown: AutocompleteDropdown = this.emojiDropdown;

        const applySuggestion = (replacement: string): void => {
          this.attrs.composer.editor.replaceBeforeCursor(autocompleting.absoluteStart - 1, replacement + ' ', false);
          this.emojiDropdown.hide();
        };

        const makeSuggestion = ({ emoji, name, code }: { emoji: string; name: string; code: string }) => {
          return (
            <Tooltip text={name}>
              <button
                type="button"
                key={emoji}
                onclick={() => applySuggestion(emoji)}
                onmouseenter={function (this: HTMLElement) {
                  emojiDropdown.setIndex($(this).parent().index() - 1);
                }}
              >
                <img alt={emoji} className="emoji" draggable={false} loading="lazy" src={`${resolvedCdn}72x72/${code}.png`} title={name} />
              </button>
            </Tooltip>
          );
        };

        const buildSuggestions = (): boolean => {
          const similarEmoji: string[] = [];

          // Build a regular expression to do a fuzzy match of the given input string
          const fuzzyRegexp = (str: string): RegExp => {
            const reEscape = new RegExp('\\(([' + '+.*?[]{}()^$|\\'.replace(/(.)/g, '\\$1') + '])\\)', 'g');
            return new RegExp('(.*)' + str.toLowerCase().replace(/(.)/g, '($1)(.*?)').replace(reEscape, '(\\$1)') + '$', 'i');
          };
          const regTyped = fuzzyRegexp(typed);

          let maxSuggestions = 40;

          const findMatchingEmojis = (matcher: (name: string, emoji: string) => boolean | undefined): void => {
            for (let i = 0; i < emojiKeys.length && maxSuggestions > 0; i++) {
              const curEmoji = emojiKeys[i];

              if (similarEmoji.indexOf(curEmoji) === -1) {
                const names = emojiMap![curEmoji];
                for (const name of names) {
                  if (matcher(name, curEmoji)) {
                    --maxSuggestions;
                    similarEmoji.push(curEmoji);
                    break;
                  }
                }
              }
            }
          };

          // First, try to find all emojis starting with the given string
          findMatchingEmojis((emojiName, emoji) => {
            // If no input is provided yet, match the most common emojis.
            if (!typed) {
              return this.commonEmoji?.includes(emoji);
            }

            return emojiName.indexOf(typed) === 0;
          });

          // If there are still suggestions left, try for some fuzzy matches
          findMatchingEmojis((emojiName) => regTyped.test(emojiName));

          const suggestions = similarEmoji
            .map((emoji) => ({
              emoji,
              name: emojiMap![emoji][0],
              code: getEmojiIconCode(emoji),
            }))
            .map(makeSuggestion);

          if (suggestions.length) {
            this.emojiDropdown.items = suggestions;
            m.render(this.$('.ComposerBody-emojiDropdownContainer')[0], this.emojiDropdown.render());

            this.emojiDropdown.show();
            const coordinates = this.attrs.composer.editor.getCaretCoordinates(autocompleting.absoluteStart);
            const width = this.emojiDropdown.$().outerWidth()!;
            const height = this.emojiDropdown.$().outerHeight()!;
            const parent = this.emojiDropdown.$().offsetParent();
            let left = coordinates.left;
            let top = coordinates.top + 15;

            // Keep the dropdown inside the editor.
            if (top + height > parent.height()!) {
              top = coordinates.top - height - 15;
            }
            if (left + width > parent.width()!) {
              left = parent.width()! - width;
            }

            // Prevent the dropdown from going off screen on mobile
            // When compact, the composer clips what's above its content.
            const area = this.attrs.composer.coversScreen?.() && parent.closest('.Composer.compact .Composer-content, .Composer').offset();
            const ceiling = area ? area.top : $(document).scrollTop()!;
            top = Math.max(ceiling - parent.offset()!.top, top);
            left = Math.max(-parent.offset()!.left, left);

            this.emojiDropdown.show(left, top);
          }

          return suggestions.length > 0;
        };

        if (buildSuggestions()) {
          this.emojiStart = autocompleting.absoluteStart;
          this.emojiDropdown.setIndex(0);
          this.emojiDropdown.$().scrollTop(0);
        }
      }
    });
  });

  extend('flarum/common/components/TextEditor', 'toolbarItems', function (this: any, items) {
    const self = this as EmojiTextEditor;
    items.add(
      'emoji',
      <TextEditorButton onclick={() => self.attrs.composer.editor.insertAtCursor(' :', false)} icon="far fa-smile">
        {app.translator.trans('flarum-emoji.forum.composer.emoji_tooltip')}
      </TextEditorButton>
    );
  });
}
