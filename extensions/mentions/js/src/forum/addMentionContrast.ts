import { extend } from 'flarum/common/extend';
import type Component from 'flarum/common/Component';
import textContrastClass from 'flarum/common/helpers/textContrastClass';
import AbstractPost from 'flarum/forum/components/AbstractPost';
import ComposerPostPreview from 'flarum/forum/components/ComposerPostPreview';

function applyContrast(element: Element) {
  // Rendered HTML never has the class, so mentions with it are ones already done.
  element
    .querySelectorAll<HTMLElement>(':is(.GroupMention--colored, .TagMention--colored):not([class*="text-contrast--"])')
    .forEach((mention) => mention.classList.add(textContrastClass(getComputedStyle(mention).getPropertyValue('--color').trim())));
}

export default function addMentionContrast() {
  // Not Post: private messages extend AbstractPost directly.
  extend(AbstractPost.prototype, ['oncreate', 'onupdate'], function () {
    applyContrast(this.element);
  });

  extend(ComposerPostPreview.prototype, 'renderPreview', function () {
    applyContrast(this.element);
  });

  // Shows copies of messages, outside any post component.
  extend('ext:flarum/messages/forum/components/MessageFlagModal', ['oncreate', 'onupdate'], function (this: Component) {
    applyContrast(this.element);
  });
}
