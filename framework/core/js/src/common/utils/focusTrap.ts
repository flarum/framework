import { createFocusTrap as _createFocusTrap } from 'focus-trap';

/**
 * Creates a focus trap for the given element with the given options.
 * 
 * This function applies some default options that are different to the library.
 * Your own options still override these custom defaults:
 * 
 * ```json
 * {
     escapeDeactivates: false,
     tabbableOptions: { getShadowRoot: true },
 * }
 * ```
 * 
 * `getShadowRoot` lets the trap find controls inside web components with an open shadow root.
 *
 * @param element The element to be the focus trap, or a selector that will be used to find the element.
 * 
 * @see https://github.com/focus-trap/focus-trap#readme - Library documentation
 */
function createFocusTrap(...args: Parameters<typeof _createFocusTrap>): ReturnType<typeof _createFocusTrap> {
  args[1] = {
    escapeDeactivates: false,
    ...args[1],
    tabbableOptions: { getShadowRoot: true, ...args[1]?.tabbableOptions },
  };

  return _createFocusTrap(...args);
}

export * from 'focus-trap';
export { createFocusTrap };
