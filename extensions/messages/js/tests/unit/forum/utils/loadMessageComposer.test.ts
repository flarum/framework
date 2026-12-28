import { fileURLToPath } from 'node:url';
import { jest } from '@jest/globals';

it('evaluates the message composer only once the core class it extends has loaded', async () => {
  const steps: string[] = [];

  jest.unstable_mockModule('flarum/forum/components/ComposerBody', async () => {
    steps.push('core requested');
    await new Promise((resolve) => setTimeout(resolve, 10));
    steps.push('core loaded');

    return { default: class {} };
  });
  jest.unstable_mockModule(fileURLToPath(new URL('../../../../src/forum/components/MessageComposer.tsx', import.meta.url)), () => {
    steps.push('message composer');

    return { default: class {} };
  });

  const { default: loadMessageComposer } = await import('../../../../src/forum/utils/loadMessageComposer');
  await loadMessageComposer();

  expect(steps).toEqual(['core requested', 'core loaded', 'message composer']);
});
