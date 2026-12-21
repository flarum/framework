import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import RunLog from '../../../src/admin/components/RunLog';

/* jsdom has no layout: each test says how tall the log's box and its content are. */
interface Geometry {
  scrollTop: number;
  scrollHeight: number;
  clientHeight: number;
}

const observers: { callback: () => void; disconnected: boolean }[] = [];

beforeAll(() => {
  bootstrapAdmin();
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));

  (globalThis as any).ResizeObserver = class {
    entry: { callback: () => void; disconnected: boolean };
    constructor(callback: () => void) {
      this.entry = { callback, disconnected: false };
      observers.push(this.entry);
    }
    observe() {}
    disconnect() {
      this.entry.disconnected = true;
    }
  };
});

let root: HTMLElement;
let lines: string[];

function mount(count: number) {
  observers.length = 0;
  root = document.createElement('div');
  document.body.append(root);
  lines = Array.from({ length: count }, (_, i) => 'Line ' + (i + 1));
  m.mount(root, { view: () => m(RunLog, { lines, open: true }) });
}

function log(): HTMLElement {
  return root.querySelector('.ExtensionManager-log') as HTMLElement;
}

function newLinesButton(): HTMLElement | null {
  return root.querySelector('.ExtensionManager-logNew');
}

function layout(g: Geometry): Geometry {
  const box = log();
  Object.defineProperty(box, 'scrollHeight', { configurable: true, get: () => g.scrollHeight });
  Object.defineProperty(box, 'clientHeight', { configurable: true, get: () => g.clientHeight });
  Object.defineProperty(box, 'scrollTop', { configurable: true, get: () => g.scrollTop, set: (v: number) => (g.scrollTop = v) });

  return g;
}

/* A resize fires the observer and nothing else: no scroll event, and no redraw unless the log asks for one. */
function resize() {
  observers.forEach((o) => o.callback());
}

function scrollTo(g: Geometry, top: number) {
  g.scrollTop = top;
  log().dispatchEvent(new Event('scroll'));
  m.redraw.sync();
}

function addLine() {
  lines = [...lines, 'Line ' + (lines.length + 1)];
  m.redraw.sync();
}

afterEach(() => {
  m.mount(root, null);
  root.remove();
});

describe('the update log', () => {
  /* Narrowing wraps lines: the newest one moves below the box, and a finished run has no poll left to bring it back. */
  it('keeps the newest line in view when the box gets narrower', () => {
    mount(12);
    const g = layout({ scrollTop: 80, scrollHeight: 400, clientHeight: 320 });

    g.scrollHeight = 800;
    resize();

    expect(g.scrollTop).toBe(800);
    expect(newLinesButton()).toBeNull();
  });

  /* Paused while reading, then widened until every line fits: there is nothing below to point at. */
  it('follows again once a wider box fits every line', () => {
    mount(8);
    const g = layout({ scrollTop: 480, scrollHeight: 800, clientHeight: 320 });
    scrollTo(g, 0);

    g.scrollHeight = 230;
    g.clientHeight = 230;
    resize();
    m.redraw.sync(); // the redraw the log asked for
    expect(root.querySelector('.ExtensionManager-logBox--more')).toBeNull();

    g.scrollHeight = 256;
    g.clientHeight = 256;
    addLine();

    expect(newLinesButton()).toBeNull();
  });

  it('stays where the reader is, with the fade and the button, while there is more below', () => {
    mount(20);
    const g = layout({ scrollTop: 180, scrollHeight: 500, clientHeight: 320 });
    scrollTo(g, 0);

    g.scrollHeight = 526;
    addLine();

    expect(g.scrollTop).toBe(0);
    expect(root.querySelector('.ExtensionManager-logBox--more')).not.toBeNull();
    expect(newLinesButton()).not.toBeNull();
  });

  /* The button goes away when pressed; focus moves to the log instead of dropping to the page. */
  it('moves focus to the log when "New lines below" is pressed', () => {
    mount(20);
    const g = layout({ scrollTop: 180, scrollHeight: 500, clientHeight: 320 });
    scrollTo(g, 0);
    g.scrollHeight = 526;
    addLine();

    newLinesButton()!.click();
    m.redraw.sync();

    expect(g.scrollTop).toBe(526);
    expect(newLinesButton()).toBeNull();
    expect(document.activeElement).toBe(log());
    expect(log().getAttribute('tabindex')).toBe('0');
    expect(log().getAttribute('aria-label')).toBe('Update log');
  });

  /* Core's Button wraps the label, so a long translation truncates instead of running out of the button. */
  it('draws the button with core Button label wrappers', () => {
    mount(20);
    const g = layout({ scrollTop: 180, scrollHeight: 500, clientHeight: 320 });
    scrollTo(g, 0);
    g.scrollHeight = 526;
    addLine();

    expect(newLinesButton()!.querySelector('.Button-label')).not.toBeNull();
  });

  it('stops watching the box once the log is gone', () => {
    mount(3);
    m.mount(root, null);

    expect(observers.length).toBe(1);
    expect(observers[0].disconnected).toBe(true);
  });
});
