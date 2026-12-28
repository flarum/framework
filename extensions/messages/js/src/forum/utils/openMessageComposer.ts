import app from 'flarum/forum/app';
import type DialogMessage from '../../common/models/DialogMessage';
import type { IMessageComposerAttrs } from '../components/MessageComposer';
import loadMessageComposer from './loadMessageComposer';

/** Core sets the excluded ones itself, whatever it is given. `Omit` would lose the names of the others, as attrs have an index signature. */
export type OpenMessageComposerAttrs = Partial<IMessageComposerAttrs> & { composer?: never; disabled?: never; onTextEditorBuilt?: never };

/** The new conversation joins the list without taking it off screen. */
function refreshDialogs(message: DialogMessage): void {
  const dialog = message.dialog();

  if (app.dialogs.hasItems()) {
    app.dialogs.revalidate();
  } else if (dialog && m.route.param('id') === dialog.id()) {
    // Going to another conversation loads an empty list; staying in this one doesn't.
    app.dialogs.refresh();
  }
}

/**
 * Open the composer on a new message, or on a reply when given `replyingTo`.
 *
 * It doesn't check that the member may send messages: that is up to whatever
 * offers it. A reply opened from within its own conversation needs an
 * `onsubmit` that adds the message to the stream on screen.
 *
 * @return Whether it opened: not when the member chose to keep what they were already writing.
 */
export default async function openMessageComposer(attrs: OpenMessageComposerAttrs = {}): Promise<boolean> {
  const composerAttrs = { user: app.session.user, onsubmit: refreshDialogs, ...attrs };

  await app.composer.load(loadMessageComposer, composerAttrs);

  const opened = app.composer.body.attrs === composerAttrs;

  // Also when it didn't open: what the member chose to keep may be minimized.
  await app.composer.show();

  return opened;
}
