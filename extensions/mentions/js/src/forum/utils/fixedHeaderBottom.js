/**
 * The bottom edge of the header that stays fixed over the top of the page
 * (on a phone, the navigation bar and any title row below it), or 0 when there is none.
 */
export default function fixedHeaderBottom() {
  const bottom = $('#header, #app-navigation')
    .toArray()
    .filter((header) => getComputedStyle(header).position === 'fixed')
    .reduce((bottom, header) => Math.max(bottom, header.getBoundingClientRect().bottom), 0);

  // The title row slides in and out (core's PhoneHeaderLogo.less, which sets
  // this property), so where it is now isn't always where it stays.
  const page = document.getElementById('app');
  const row = document.querySelector('.App--phoneHeaderLogo:not(.titleRowHidden) #content .App-titleControl');
  const hasRow = row && getComputedStyle(page).getPropertyValue('--title-row-offset').trim();

  return bottom && hasRow ? bottom + row.offsetHeight : bottom;
}
