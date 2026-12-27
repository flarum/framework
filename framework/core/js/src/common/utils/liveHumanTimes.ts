import humanTime from './humanTime';

function updateHumanTimes() {
  document.querySelectorAll<HTMLElement>('[data-humantime]').forEach((element) => {
    const ago = humanTime(element.getAttribute('datetime')!);
    const text = element.firstChild;

    // Mithril keeps the text node to update it later, so it can't be replaced.
    if (text instanceof Text) {
      if (text.data !== ago) text.data = ago;
    } else {
      element.textContent = ago;
    }
  });
}

/**
 * The `liveHumanTimes` initializer sets up a loop every 10 seconds to update
 * timestamps rendered with the `humanTime` helper.
 */
export default function liveHumanTimes() {
  setInterval(updateHumanTimes, 10000);
}
