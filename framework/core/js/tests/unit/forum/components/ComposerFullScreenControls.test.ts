import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';
import Composer from '../../../../src/forum/components/Composer';
import ComposerState from '../../../../src/forum/states/ComposerState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

const render = (position: string, short: boolean) => {
  const state = new ComposerState();
  state.position = position;
  state.body = { componentClass: { view: () => m('div') }, attrs: {} };
  jest.spyOn(state, 'isShortScreen').mockReturnValue(short);
  for (const method of ['minimize', 'close', 'exitFullScreen'] as const) jest.spyOn(state, method).mockImplementation(() => Promise.resolve() as any);

  const composer = Object.create(Composer.prototype);
  composer.attrs = { state };
  composer.state = state;

  return { state, out: mq({ view: () => composer.view() }) };
};

describe('a full-screen composer on a short screen', () => {
  test('can be minimized in one tap', () => {
    const { state, out } = render(ComposerState.Position.FULLSCREEN, true);

    out.click('.Composer-controls .item-minimize button');

    expect(state.minimize).toHaveBeenCalled();
    expect(state.close).not.toHaveBeenCalled();
  });

  test('can be closed in one tap', () => {
    const { state, out } = render(ComposerState.Position.FULLSCREEN, true);

    out.click('.Composer-controls .item-close button');

    expect(state.close).toHaveBeenCalled();
    expect(state.minimize).not.toHaveBeenCalled();
  });

  test('can still leave full screen', () => {
    const { state, out } = render(ComposerState.Position.FULLSCREEN, true);

    out.click('.Composer-controls .item-exitFullScreen button');

    expect(state.exitFullScreen).toHaveBeenCalled();
  });
});

describe('a full-screen composer on a taller screen', () => {
  test('only offers to leave full screen', () => {
    const { out } = render(ComposerState.Position.FULLSCREEN, false);

    out.should.have('.Composer-controls .item-exitFullScreen');
    out.should.not.have('.Composer-controls .item-minimize');
    out.should.not.have('.Composer-controls .item-close');
  });
});

describe('a docked composer', () => {
  test.each([true, false])('keeps its controls (short screen: %s)', (short) => {
    const { out } = render(ComposerState.Position.NORMAL, short);

    for (const item of ['minimize', 'fullScreen', 'close']) out.should.have(`.Composer-controls .item-${item}`);
    out.should.not.have('.Composer-controls .item-exitFullScreen');
  });
});
