import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import RunLog from '../../../src/admin/components/RunLog';
import RunPanel from '../../../src/admin/components/RunPanel';

/* jsdom has no layout: each test says how tall the log's box and its content are. */
interface Geometry {
  scrollTop: number;
  scrollHeight: number;
  clientHeight: number;
}

interface Observer {
  callback: () => void;
  target: Element | null;
  disconnected: boolean;
}

const observers: Observer[] = [];

beforeAll(() => {
  bootstrapAdmin();
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));

  // A panel polls while a run is live; these tests only read what it draws.
  (app as any).request = () => new Promise(() => {});

  (globalThis as any).ResizeObserver = class {
    entry: Observer;
    constructor(callback: () => void) {
      this.entry = { callback, target: null, disconnected: false };
      observers.push(this.entry);
    }
    observe(target: Element) {
      this.entry.target = target;
    }
    disconnect() {
      this.entry.disconnected = true;
    }
  };
});

let root: HTMLElement;
let lines: string[];

function mount(count: number, open = true) {
  observers.length = 0;
  root = document.createElement('div');
  document.body.append(root);
  lines = Array.from({ length: count }, (_, i) => 'Line ' + (i + 1));
  m.mount(root, { view: () => m(RunLog, { lines, open }) });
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
  Object.defineProperty(box, 'scrollTop', { configurable: true, get: () => g.scrollTop, set: (v: number) => (g.scrollTop = Math.min(v, g.scrollHeight - g.clientHeight)) });

  return g;
}

/* A resize fires the observer and nothing else: no scroll event, and no redraw unless the log asks for one. */
function resize() {
  observers.filter((o) => o.target === log() && !o.disconnected).forEach((o) => o.callback());
}

/* Returns whether the scroll asked for a redraw: the forced one below would hide a missing request. */
function scrollTo(g: Geometry, top: number): boolean {
  const event: Event & { redraw?: boolean } = new Event('scroll');
  m.redraw.sync(); // a real log has settled before anyone can scroll it
  g.scrollTop = top;
  log().dispatchEvent(event);
  m.redraw.sync();

  return event.redraw !== false;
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
  it('scrolls to the newest line when a line arrives while following', () => {
    mount(12);
    const g = layout({ scrollTop: 80, scrollHeight: 400, clientHeight: 320 });

    g.scrollHeight = 426;
    addLine();

    expect(g.scrollTop).toBe(106);
    expect(newLinesButton()).toBeNull();
  });

  it('opens on the newest line', () => {
    mount(12, false);
    const g = layout({ scrollTop: 0, scrollHeight: 400, clientHeight: 320 });
    const details = root.querySelector('details') as HTMLDetailsElement;

    details.open = true;
    details.dispatchEvent(new Event('toggle'));

    expect(g.scrollTop).toBe(80);
  });

  it('follows again for the next run after the last one was scrolled up', () => {
    observers.length = 0;
    root = document.createElement('div');
    document.body.append(root);
    const run = (id: string, count: number) => ({
      id,
      state: 'failed',
      phase: 'finalise',
      items: [],
      index: 0,
      log: Array.from({ length: count }, (_, i) => id + ' line ' + (i + 1)),
      error: null,
      errorStep: null,
      packages: ['acme/widget'],
      mode: 'update',
      migrations: [],
    });
    let current = run('r1', 20);
    const attrs = () => ({
      run: current,
      driver: null,
      busy: false,
      stale: false,
      rollbackNote: null,
      onprogress: () => {},
      ondone: () => {},
      onrollback: () => {},
      ondismiss: () => {},
    });
    m.mount(root, { view: () => m(RunPanel, attrs()) });

    const first = layout({ scrollTop: 180, scrollHeight: 500, clientHeight: 320 });
    scrollTo(first, 0);
    expect(root.querySelector('.ExtensionManager-logBox--more')).not.toBeNull();

    current = run('r2', 21);
    m.redraw.sync();
    const next = layout({ scrollTop: 0, scrollHeight: 526, clientHeight: 320 });
    current = { ...current, log: [...current.log, 'r2 line 22'] };
    next.scrollHeight = 552;
    m.redraw.sync();

    expect(next.scrollTop).toBe(232);
    expect(newLinesButton()).toBeNull();
    expect(root.querySelector('.ExtensionManager-logBox--more')).toBeNull();
  });

  /* Narrowing wraps lines: the newest one moves below the box, and a finished run has no poll left to bring it back. */
  it('keeps the newest line in view when the box gets narrower', () => {
    mount(12);
    const g = layout({ scrollTop: 80, scrollHeight: 400, clientHeight: 320 });

    g.scrollHeight = 800;
    resize();

    expect(g.scrollTop).toBe(480);
    expect(newLinesButton()).toBeNull();
  });

  /* The scroll event for the log's own move to the bottom can arrive after the box has narrowed again. */
  it('does not take a late scroll event after narrowing for the reader scrolling up', () => {
    mount(12);
    const g = layout({ scrollTop: 80, scrollHeight: 400, clientHeight: 320 });
    m.redraw.sync();

    g.scrollHeight = 800;
    log().dispatchEvent(new Event('scroll'));
    resize();
    m.redraw.sync();

    expect(g.scrollTop).toBe(480);
    expect(root.querySelector('.ExtensionManager-logBox--more')).toBeNull();
  });

  it('follows again once a wider box fits every line', () => {
    mount(8);
    const g = layout({ scrollTop: 480, scrollHeight: 800, clientHeight: 320 });
    scrollTo(g, 0);

    g.scrollHeight = 230;
    g.clientHeight = 230;
    resize();
    m.redraw.sync();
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

  it('follows again once the reader scrolls back down', () => {
    mount(20);
    const g = layout({ scrollTop: 180, scrollHeight: 500, clientHeight: 320 });
    expect(scrollTo(g, 0)).toBe(true);
    expect(scrollTo(g, 50)).toBe(false);
    g.scrollHeight = 526;
    addLine();
    expect(newLinesButton()).not.toBeNull();

    expect(scrollTo(g, 206)).toBe(true);
    expect(root.querySelector('.ExtensionManager-logBox--more')).toBeNull();
    expect(newLinesButton()).toBeNull();

    g.scrollHeight = 552;
    addLine();
    expect(g.scrollTop).toBe(232);
  });

  it('moves focus to the log when "New lines below" is pressed', () => {
    mount(20);
    const g = layout({ scrollTop: 180, scrollHeight: 500, clientHeight: 320 });
    scrollTo(g, 0);
    g.scrollHeight = 526;
    addLine();

    newLinesButton()!.click();
    m.redraw.sync();

    expect(g.scrollTop).toBe(206);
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

  it('has a name for the step other extensions take part in', () => {
    root = document.createElement('div');
    document.body.append(root);
    const run = {
      id: 'r1',
      state: 'running',
      phase: 'finalise',
      items: ['code cache', 'other extensions', 'check the site again'],
      index: 1,
      log: [],
      error: null,
      errorStep: null,
      packages: ['acme/widget'],
      mode: 'update',
      migrations: [],
    };
    const noop = () => {};
    m.mount(root, {
      view: () =>
        m(RunPanel, {
          run,
          driver: null,
          busy: false,
          stale: false,
          rollbackNote: null,
          onprogress: noop,
          ondone: noop,
          onrollback: noop,
          ondismiss: noop,
        } as any),
    });

    expect(root.textContent).toContain('Letting other extensions finish');
  });
});
