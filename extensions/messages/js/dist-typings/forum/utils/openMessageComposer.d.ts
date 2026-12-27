import type { IMessageComposerAttrs } from '../components/MessageComposer';
/** Core sets the excluded ones itself, whatever it is given. `Omit` would lose the names of the others, as attrs have an index signature. */
export type OpenMessageComposerAttrs = Partial<IMessageComposerAttrs> & {
    composer?: never;
    disabled?: never;
    onTextEditorBuilt?: never;
};
/**
 * Open the composer on a new message, or on a reply when given `replyingTo`.
 *
 * It doesn't check that the member may send messages: that is up to whatever
 * offers it. A reply opened from within its own conversation needs an
 * `onsubmit` that adds the message to the stream on screen.
 *
 * @return Whether it opened: not when the member chose to keep what they were already writing.
 */
export default function openMessageComposer(attrs?: OpenMessageComposerAttrs): Promise<boolean>;
