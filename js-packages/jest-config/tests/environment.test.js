/**
 * @jest-environment ./environment.cjs
 */
import { createRequire } from 'module';

const require = createRequire(import.meta.url);
const readyStateAtLoad = document.readyState;

test("tests run in this package's own jsdom", () => {
  expect(navigator.userAgent).toContain(`jsdom/${require('jsdom/package.json').version}`);
});

test('the page has loaded before any test runs', () => {
  expect(readyStateAtLoad).toBe('complete');
});
