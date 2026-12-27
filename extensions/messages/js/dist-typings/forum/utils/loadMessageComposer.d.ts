/**
 * Core loads `ComposerBody` on demand, and `MessageComposer` extends it: it has
 * to be there before `MessageComposer` is evaluated.
 */
export default function loadMessageComposer(): Promise<typeof import("../components/MessageComposer")>;
