/**
 * The height of what the header covers at the top of a phone's screen: the bar
 * and, with the logo in it, the title row below while that is showing.
 */
export default function phoneHeaderHeight(): number {
  // Unlike offsetHeight, this measures a bar that a theme hides to show its own.
  const bar = $('#app-navigation').outerHeight() ?? 0;
  const row = document.querySelector<HTMLElement>('.App--phoneHeaderLogo #content .App-titleControl');

  if (!row) return bar;

  // PhoneHeaderLogo.less sets this while the title is in a row of its own.
  const hasRow = !!getComputedStyle(document.getElementById('app')!).getPropertyValue('--title-row-offset').trim();

  if (!hasRow) return bar;

  // Being open or focused from the keyboard keeps the row showing (PhoneHeaderLogo.less).
  const hidden = row.matches('.titleRowHidden .App-titleControl:not(.open)') && !row.querySelector(':focus-visible');

  return bar + (hidden ? 0 : row.offsetHeight);
}
