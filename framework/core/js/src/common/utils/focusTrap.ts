import { createFocusTrap as _createFocusTrap, type FocusTrap, type Options } from 'focus-trap';
import { tabbable } from 'tabbable';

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
  const options = (args[1] = {
    escapeDeactivates: false,
    ...args[1],
    tabbableOptions: { getShadowRoot: true, ...args[1]?.tabbableOptions },
  });

  return watchFocusedControl(_createFocusTrap(...args), args[0], options);
}

/**
 * Finds the first control Tab can reach in the given element, including those
 * inside web components with an open shadow root.
 */
function firstTabbable(container: Element, options: Options['tabbableOptions'] = { getShadowRoot: true }): HTMLElement | undefined {
  return tabbable(container, options)[0] as HTMLElement | undefined;
}

/**
 * The library only lists the controls again on Tab, and does not notice changes
 * inside a shadow root. This lists them whenever focus moves within the trap,
 * and brings focus back into it if the focused control is removed.
 */
function watchFocusedControl(trap: FocusTrap, elements: Parameters<typeof _createFocusTrap>[0], options: Options): FocusTrap {
  const { activate, deactivate, updateContainerElements } = trap;
  let focused: Element | null = null;

  const containers = () =>
    [elements].flat().flatMap((element) => (typeof element === 'string' ? (document.querySelector(element) ?? []) : (element ?? []))) as Element[];

  const observer = new MutationObserver(() => {
    if (!focused || focused.isConnected) return;

    focused = null;

    if (trap.paused || document.activeElement !== document.body) return;

    const fallback = typeof options.fallbackFocus === 'function' ? options.fallbackFocus() : options.fallbackFocus;
    const next =
      containers()
        .map((container) => firstTabbable(container, options.tabbableOptions))
        .find(Boolean) ?? (typeof fallback === 'string' ? document.querySelector<HTMLElement>(fallback) : fallback);

    next?.focus();
  });

  const onFocusIn = (e: FocusEvent) => {
    if (trap.paused) return;

    const path = e.composedPath();
    const container = containers().find((container) => path.includes(container));

    observer.disconnect();
    focused = null;

    if (!container) return;

    focused = path[0] as Element;
    path
      .slice(0, path.indexOf(container) + 1)
      .filter((node) => node === container || node instanceof ShadowRoot)
      .forEach((node) => observer.observe(node as Node, { childList: true, subtree: true }));

    // Throws if there is nothing to Tab to and no fallback. Focus is on a
    // control in the trap, so there is nothing to put right.
    try {
      updateContainerElements.call(trap, elements);
    } catch {}
  };

  const stop = () => {
    window.removeEventListener('focusin', onFocusIn, true);
    observer.disconnect();
    focused = null;
  };

  trap.activate = (activateOptions) => {
    // On the window, so that it runs before the trap's own listener.
    window.addEventListener('focusin', onFocusIn, true);

    try {
      return activate.call(trap, activateOptions);
    } catch (e) {
      stop();
      throw e;
    }
  };

  trap.deactivate = (deactivateOptions) => {
    stop();

    return deactivate.call(trap, deactivateOptions);
  };

  trap.updateContainerElements = (containerElements) => {
    elements = containerElements;

    return updateContainerElements.call(trap, containerElements);
  };

  return trap;
}

export * from 'focus-trap';
export { createFocusTrap, firstTabbable };
