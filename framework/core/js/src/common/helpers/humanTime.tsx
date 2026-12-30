import dayjs from 'dayjs';
import type Mithril from 'mithril';
import app from '../app';
import humanTimeUtil from '../utils/humanTime';

/**
 * The `humanTime` helper displays a time in a human-friendly time-ago format
 * (e.g. '12 days ago'), wrapped in a <time> tag with other information about
 * the time.
 */
export default function humanTime(time: Date): Mithril.Vnode {
  const d = dayjs(time);

  const datetime = d.format();
  const full = app.translator.formatDateTime(d, 'core.lib.datetime_formats.fullTime');
  const ago = humanTimeUtil(time);

  // Mithril only writes text that differs from its last render, but
  // liveHumanTimes may have moved what's on screen on since.
  const correct = ({ dom }: Mithril.VnodeDOM) => {
    if (dom.textContent !== ago) dom.firstChild!.nodeValue = ago;
  };

  return (
    <time pubdate datetime={datetime} title={full} data-humantime onupdate={correct}>
      {ago}
    </time>
  );
}
