/**
 * Core loads `ComposerBody` on demand, and `MessageComposer` extends it: it has
 * to be there before `MessageComposer` is evaluated.
 */
export default async function loadMessageComposer() {
  await import('flarum/forum/components/ComposerBody');

  return import('../components/MessageComposer');
}
