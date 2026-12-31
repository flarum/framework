import { createFocusTrap as _createFocusTrap, type FocusTrap, type Options } from 'focus-trap';
import { isFocusable, tabbable, type FocusableElement } from 'tabbable';

type Containers = Parameters<typeof _createFocusTrap>[0];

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
 * Without `initialFocus`, a control in the trap that already has focus keeps it.
 *
 * With `clickOutsideDeactivates`, a click on something that can take focus itself,
 * such as an input, does not return focus to where it was before.
 *
 * @param element The element to be the focus trap, or a selector that will be used to find the element.
 * 
 * @see https://github.com/focus-trap/focus-trap#readme - Library documentation
 */
function createFocusTrap(element: Containers, options: Options = {}): FocusTrap {
  const { initialFocus, clickOutsideDeactivates, returnFocusOnDeactivate = true } = options;
  const tabbableOptions = { getShadowRoot: true, ...options.tabbableOptions };

  const trap = _createFocusTrap(element, {
    escapeDeactivates: false,
    ...options,
    tabbableOptions,
    // For a control in a shadow root, the library would focus its host instead.
    initialFocus: initialFocus ?? (() => (hasFocusWithin(element, options.document) ? false : undefined)),
    clickOutsideDeactivates: (e) => {
      const deactivates = typeof clickOutsideDeactivates === 'function' ? clickOutsideDeactivates(e) : !!clickOutsideDeactivates;

      // Before the library does, as it would return focus whatever was clicked.
      if (deactivates && e.type !== 'click') {
        const target = e.composedPath()[0] as FocusableElement;
        trap.deactivate({ returnFocus: returnFocusOnDeactivate && !isFocusable(target, tabbableOptions) });
      }

      return deactivates;
    },
  });

  return trap;
}

function hasFocusWithin(containers: Containers, doc: Document = document): boolean {
  return [containers].flat().some((container) => {
    const element = typeof container === 'string' ? doc.querySelector(container) : container;
    // Not the document's, as the container may be in a shadow root itself.
    const root = element?.getRootNode() as Document | ShadowRoot | undefined;

    return !!element && element.contains(root?.activeElement ?? null);
  });
}

/**
 * Finds the first control Tab can reach in the given element, including those
 * inside web components with an open shadow root.
 */
function firstTabbable(container: Element): FocusableElement | undefined {
  return tabbable(container, { getShadowRoot: true })[0];
}

export * from 'focus-trap';
export { createFocusTrap, firstTabbable };
