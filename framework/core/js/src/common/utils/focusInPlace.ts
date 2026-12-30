import getCaretCoordinates from 'textarea-caret';

/**
 * Focus a field that's in view already, without scrolling the page to it.
 *
 * With the soft keyboard up, iOS would scroll the page to center the field all
 * the same, and at the page's end that pushes a composer that covers the screen
 * partly off it. The browser then doesn't scroll a textarea to its cursor
 * either, so that's done here.
 */
export default function focusInPlace(field: HTMLElement): void {
  field.focus({ preventScroll: true });

  if (!(field instanceof HTMLTextAreaElement) || field.scrollHeight <= field.clientHeight) return;

  const cursor = field.selectionDirection === 'backward' ? field.selectionStart : field.selectionEnd;
  const { top, height } = getCaretCoordinates(field, cursor);
  const bottom = top + (height || 0);

  if (top < field.scrollTop) {
    field.scrollTop = top;
  } else if (bottom > field.scrollTop + field.clientHeight) {
    field.scrollTop = bottom - field.clientHeight;
  }
}
