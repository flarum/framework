import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Stream from 'flarum/common/utils/Stream';
import { jest } from '@jest/globals';
import { composerTop } from '../../../src/forum/iframeResizer';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

const coreJsDir = resolve(dirname(fileURLToPath(import.meta.url)), '../../../../../../framework/core/js');

beforeAll(() => {
  const cwd = process.cwd();

  try {
    process.chdir(coreJsDir);
    bootstrapForum();
  } finally {
    process.chdir(cwd);
  }
});

describe('where the composer starts in the iframe', () => {
  it.each([
    ['phone', { scrollTop: 1500, offsetTop: 500 }, 1000],
    ['phone', { scrollTop: 100, offsetTop: 500 }, 0],
    ['phone', {}, 0],
    ['tablet', { scrollTop: 1500, offsetTop: 500 }, 0],
  ])('on a %s with the parent page at %j is %i', (screen, info, top) => {
    jest.spyOn(app, 'screen').mockReturnValue(screen as ReturnType<typeof app.screen>);
    app.pageInfo = Stream(info);

    expect(composerTop()).toBe(top);
  });
});
