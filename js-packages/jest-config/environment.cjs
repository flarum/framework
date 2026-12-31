const { default: JSDOMEnvironment } = require('@jest/environment-jsdom-abstract');
const jsdom = require('jsdom');

/**
 * Jest's jsdom environment on this package's own jsdom: `jest-environment-jsdom`
 * pins one several majors old. The abstract environment was added in Jest 30,
 * but runs under Jest 29 too.
 */
module.exports = class extends JSDOMEnvironment {
  constructor(config, context) {
    super(config, context, jsdom);
  }

  async setup() {
    await super.setup();

    // jsdom fires `load` asynchronously, which would otherwise be during the first test.
    if (this.global.document.readyState !== 'complete') {
      await new Promise((resolve) => this.global.addEventListener('load', resolve, { once: true }));
    }
  }
};
