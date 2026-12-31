/**
 * Focus a field that's in view already, without scrolling the page to it.
 *
 * With the soft keyboard up, iOS would scroll the page to center the field all
 * the same, which can push a composer that covers the screen partly off it. The
 * browser then doesn't scroll a textarea to its cursor either, so that's done
 * here.
 */
export default function focusInPlace(field: HTMLElement): void;
