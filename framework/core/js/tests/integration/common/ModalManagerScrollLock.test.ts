import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import { app } from '../../../src/forum';
import ModalManager from '../../../src/common/components/ModalManager';
import Modal from '../../../src/common/components/Modal';
import ModalManagerState from '../../../src/common/states/ModalManagerState';

const page = document.documentElement;
const frame = () => new Promise((resolve) => requestAnimationFrame(resolve));

let root: HTMLElement;

beforeAll(() => {
  bootstrapForum();
  app.boot();

  // jsdom lays nothing out, so the focus trap would find nothing visible to focus.
  jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);
});

beforeEach(() => {
  app.modal = new ModalManagerState();
  root = document.createElement('div');
  document.body.append(root);
  m.mount(root, { view: () => m(ModalManager, { state: app.modal }) });
});

afterEach(() => {
  m.mount(root, null);
  root.remove();
  document.body.style.paddingRight = '';
  delete (window as any).CSS;
});

async function redraw() {
  m.redraw.sync();
  await frame();
}

async function open(stack = false) {
  await app.modal.show(TestModal, {}, stack);
  await redraw();
}

describe('the page behind a modal', () => {
  test('is locked while the modal is open', async () => {
    await open();
    expect(page.classList).toContain('scrollLocked');

    app.modal.close();
    await redraw();
    expect(page.classList).not.toContain('scrollLocked');
  });

  test.each(['iOS', 'other browsers'])('is neither moved nor taken out of the flow in %s', async (browser) => {
    (window as any).CSS = { supports: (property: string) => browser === 'iOS' && property === '-webkit-touch-callout' };
    const scrollY = jest.spyOn(window, 'scrollY', 'get').mockReturnValue(5000);
    const scrollTo = jest.spyOn(window, 'scrollTo').mockImplementation(() => {});

    await open();
    expect(document.body.style.position).toBe('');
    expect(document.body.style.top).toBe('');

    app.modal.close();
    await redraw();
    expect(scrollTo).not.toHaveBeenCalled();
    scrollTo.mockRestore();
    scrollY.mockRestore();
  });

  test('stays locked until the last of several stacked modals closes', async () => {
    await open();
    await open(true);

    app.modal.close();
    await redraw();
    expect(page.classList).toContain('scrollLocked');

    app.modal.close();
    await redraw();
    expect(page.classList).not.toContain('scrollLocked');
  });

  test('is released when the modal manager is removed', async () => {
    await open();
    m.mount(root, null);

    expect(page.classList).not.toContain('scrollLocked');
  });

  test('is given back when the modal manager is removed before the next frame', async () => {
    const frames: FrameRequestCallback[] = [];
    const content = document.getElementById('app')!;
    await open();
    expect(content.getAttribute('aria-hidden')).toBe('true');
    const requestFrame = jest.spyOn(global, 'requestAnimationFrame').mockImplementation((callback) => frames.push(callback));

    m.redraw.sync();
    m.mount(root, null);
    frames.forEach((callback) => callback(0));
    requestFrame.mockRestore();

    expect(frames).not.toHaveLength(0);
    expect(page.classList).not.toContain('scrollLocked');
    expect(content.hasAttribute('aria-hidden')).toBe(false);
  });
});

// jsdom's window is 1024px wide and its root has no width, so locking the
// page's scroll sees a 1024px scrollbar gap.
describe('the scrollbar gap', () => {
  test('is left to scrollbar-gutter where the browser supports it', async () => {
    (window as any).CSS = { supports: (property: string, value: string) => property === 'scrollbar-gutter' && value === 'stable' };
    document.body.style.paddingRight = '3px';

    await open();
    expect(document.body.style.paddingRight).toBe('3px');
  });

  test('is added to the padding of the body elsewhere, until the modal closes', async () => {
    (window as any).CSS = { supports: () => false };
    document.body.style.paddingRight = '3px';

    await open();
    expect(document.body.style.paddingRight).toBe('1027px');

    app.modal.close();
    await redraw();
    expect(document.body.style.paddingRight).toBe('3px');
  });
});

class TestModal extends Modal {
  className(): string {
    return '';
  }

  content() {
    return 'Hello, world!';
  }

  title() {
    return 'Test Modal';
  }
}
