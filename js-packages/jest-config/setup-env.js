import mixin from '@flarum/core/src/common/utils/mixin';
import ExportRegistry from '@flarum/core/src/common/ExportRegistry';
import jquery from 'jquery';
import m from 'mithril';
import dayjs from 'dayjs';
import './test-matchers';

import relativeTime from 'dayjs/plugin/relativeTime';
import localizedFormat from 'dayjs/plugin/localizedFormat';
import jsdom from 'jsdom';

dayjs.extend(relativeTime);
dayjs.extend(localizedFormat);

const dom = new jsdom.JSDOM('', {
  pretendToBeVisual: false,
});

// Fill in the globals Mithril.js needs to operate. Also, the first two are often
// useful to have just in tests.
global.window = dom.window;
global.document = dom.window.document;
global.requestAnimationFrame = (callback) => callback();

// Some other needed pollyfills.
window.$ = window.jQuery = jquery;
// Imported here, not above: Bootstrap's plugins read the global jQuery when they load.
await import('bootstrap/js/dropdown');
window.testing = true;
window.m = m;
global.dayjs = dayjs;
window.$.fn.tooltip = () => {};
window.matchMedia = (query) => ({
  matches: false,
  media: query,
  onchange: null,
  addListener: () => {},
  removeListener: () => {},
  addEventListener: () => {},
  removeEventListener: () => {},
  dispatchEvent: () => true,
});
window.scrollTo = () => {};
// ??= keeps a ResizeObserver a consumer's setupFiles already installed.
window.ResizeObserver ??= class ResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
};

// Flarum specific globals.
global.flarum = {
  extensions: {},
  reg: new (mixin(ExportRegistry, {
    checkModule: () => true,
  }))(),
};

// Prepare basic dom structure.
document.body.innerHTML = `
<div id="app">
  <main class="App-content">
    <div id="notices"></div>
    <div id="content"></div>
  </main>
</div>
`;

beforeEach(() => {
  flarum.reg.clear();
});

afterAll(() => {
  dom.window.close();
});
