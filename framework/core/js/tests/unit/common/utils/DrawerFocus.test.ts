import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import Drawer from '../../../../src/common/utils/Drawer';

const frame = () => new Promise((resolve) => requestAnimationFrame(resolve));
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('focus in the drawer', () => {
  let drawer: Drawer;
  let host: HTMLElement;

  beforeAll(() => {
    bootstrapForum();

    // jsdom lays nothing out, so the focus trap would find nothing visible to focus.
    jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);
  });

  beforeEach(async () => {
    document.body.innerHTML =
      '<div id="app"><div id="drawer"><button class="first"></button></div><div id="content"></div></div><button id="opener"></button><input id="overlay">';
    document.getElementById('opener')!.focus();
    drawer = new Drawer();
    drawer.show();
    await frame();
    await tick();

    // Added while the drawer is open, so the trap has not seen it yet.
    host = document.createElement('div');
    host.attachShadow({ mode: 'open' }).innerHTML = '<button><span></span></button>';
    document.getElementById('drawer')!.append(host);
  });

  afterEach(() => drawer.hide());

  test('a control inside a web component added while it is open can take focus', () => {
    host.shadowRoot!.querySelector('button')!.focus();

    expect(document.activeElement === host).toBe(true);
  });

  test('a click inside a web component does not end the focus trap', () => {
    const span = host.shadowRoot!.querySelector('span')!;
    span.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, composed: true }));

    expect(drawer.focusTrap.active).toBe(true);
  });

  test('an input outside the drawer keeps the focus a click gives it', async () => {
    const input = document.getElementById('overlay')!;
    input.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    input.focus();
    await tick();

    expect(document.activeElement === input).toBe(true);
  });

  test('closing the drawer returns focus to what opened it', async () => {
    drawer.hide();
    await tick();

    expect(document.activeElement === document.getElementById('opener')).toBe(true);
  });
});
