import type Mithril from 'mithril';
import type DialogMessage from '../../common/models/DialogMessage';
/**
 * What a notice in a conversation says happened. In plain words for a
 * preview, otherwise with links to the members.
 */
export default function describeEvent(message: DialogMessage, plain: true): string;
export default function describeEvent(message: DialogMessage, plain?: false): Mithril.Children;
