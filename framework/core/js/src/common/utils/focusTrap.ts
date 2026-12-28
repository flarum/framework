import { createFocusTrap as _createFocusTrap, type FocusTrap, type Options } from 'focus-trap';
import { focusable, getTabIndex, isFocusable, tabbable, type FocusableElement } from 'tabbable';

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
 * When the trap ends, focus returns to where it was before, unless it has already
 * moved to something outside the trap, such as an input that was clicked. Set
 * `setReturnFocus` to change this.
 *
 * @param element The element to be the focus trap, or a selector that will be used to find the element.
 * 
 * @see https://github.com/focus-trap/focus-trap#readme - Library documentation
 */
function createFocusTrap(element: Containers, options: Options = {}): FocusTrap {
  return new FocusKeeper(element, {
    escapeDeactivates: false,
    ...options,
    tabbableOptions: { getShadowRoot: true, ...options.tabbableOptions },
  }).trap;
}

/**
 * Finds the first control Tab can reach in the given element, including those
 * inside web components with an open shadow root.
 */
function firstTabbable(container: Element, options: Options['tabbableOptions'] = { getShadowRoot: true }): FocusableElement | undefined {
  return tabbable(container, options)[0];
}

const parentShadowRoot = (node: Node): ShadowRoot | null => {
  const root = node.getRootNode();

  return root instanceof ShadowRoot ? root : null;
};

const hasFocus = (element: Element): boolean => (element.getRootNode() as Document | ShadowRoot).activeElement === element;

const focusedElement = (): Element | null => {
  let element = document.activeElement;
  while (element?.shadowRoot?.activeElement) element = element.shadowRoot.activeElement;

  return element;
};

/**
 * Keeps focus in a trap when the control that has it goes away.
 *
 * The library tries to focus that same control again, or goes back to the
 * initial focus, and does not see changes inside a shadow root. This moves focus
 * to the control next to it instead.
 *
 * @see https://github.com/focus-trap/focus-trap/issues/1347
 */
class FocusKeeper {
  readonly trap: FocusTrap;

  /** The control in the trap that had focus last. */
  protected last: FocusableElement | null = null;

  /** Whether `last` still had focus when we last heard of it. */
  protected lastHasFocus = false;

  /** Whether the library knows about `last`, too. */
  protected lastIsKnown = false;

  /** All controls when `last` got focus, to find the ones next to it. */
  protected controls: FocusableElement[] = [];

  /** The shadow roots around `last`. Focus moving within one is not seen outside it. */
  protected roots: ShadowRoot[] = [];

  /** Whether the library has yet to set the initial focus. */
  protected starting = false;

  protected observer = new MutationObserver(() => this.onRemoval());

  constructor(
    protected elements: Containers,
    protected options: Options
  ) {
    const { initialFocus, onUnpause } = options;

    this.trap = _createFocusTrap(elements, {
      setReturnFocus: (previous) => (this.focusMovedOutside() ? false : previous),
      ...options,
      // The library also asks for this when the focused control is removed, which
      // would take the reader back to the start.
      initialFocus: () => {
        if (this.last && !this.starting) return false;
        this.starting = false;

        return typeof initialFocus === 'function' ? initialFocus() : initialFocus;
      },
      onUnpause: () => {
        this.starting = true;
        onUnpause?.();
      },
    });

    const { activate, deactivate, unpause, updateContainerElements } = this.trap;

    this.trap.activate = (activateOptions) => {
      if (this.trap.active) return this.trap;

      this.start();

      try {
        return activate.call(this.trap, activateOptions);
      } catch (e) {
        this.stop();
        throw e;
      }
    };

    this.trap.deactivate = (deactivateOptions) => {
      this.stop();

      return deactivate.call(this.trap, deactivateOptions);
    };

    this.trap.unpause = (unpauseOptions) => {
      if (this.trap.paused) this.starting = true;

      return unpause.call(this.trap, unpauseOptions);
    };

    this.trap.updateContainerElements = (containerElements) => {
      this.elements = containerElements;

      return updateContainerElements.call(this.trap, containerElements);
    };

    // Lists the controls again. Throws if there is nothing to Tab to and no
    // fallback, which is fine here, as it is only used while a control has focus.
    this.refresh = () => {
      try {
        updateContainerElements.call(this.trap, this.elements);
      } catch {}
    };
  }

  protected refresh: () => void;

  protected start(): void {
    this.starting = true;

    // On the window, so that they run before the trap's own listener.
    window.addEventListener('focusin', this.onFocusIn, true);
    window.addEventListener('focusout', this.onFocusOut, true);

    // A control that already has focus gets no event.
    const element = focusedElement();
    if (element && this.containerOf(element)) this.track(element as FocusableElement, false);
  }

  protected stop(): void {
    window.removeEventListener('focusin', this.onFocusIn, true);
    window.removeEventListener('focusout', this.onFocusOut, true);
    this.unwatch();
    this.last = null;
    this.lastHasFocus = false;
    this.controls = [];
  }

  protected containers(): Element[] {
    return [this.elements]
      .flat()
      .map((element) => (typeof element === 'string' ? document.querySelector(element) : element))
      .filter((element): element is HTMLElement | SVGElement => !!element);
  }

  protected containerOf(element: Element): Element | undefined {
    const containers = this.containers();

    for (let node: Element | undefined = element; node; node = parentShadowRoot(node)?.host) {
      const container = containers.find((container) => container.contains(node!));
      if (container) return container;
    }

    return undefined;
  }

  protected focusMovedOutside(): boolean {
    const element = document.activeElement;

    return !!element && element !== document.body && !this.containerOf(element);
  }

  protected track(element: FocusableElement, isKnown: boolean): void {
    this.unwatch();
    this.last = element;
    this.lastHasFocus = true;
    this.lastIsKnown = isKnown;
    this.controls = this.containers().flatMap((container) => focusable(container, this.options.tabbableOptions));

    for (let root = parentShadowRoot(element); root; root = parentShadowRoot(root.host)) this.roots.push(root);

    this.roots.forEach((root) => root.addEventListener('focusin', this.onFocusIn as EventListener));
    [this.containerOf(element)!, ...this.roots].forEach((node) => this.observer.observe(node, { childList: true, subtree: true }));
  }

  protected unwatch(): void {
    this.observer.disconnect();
    this.roots.forEach((root) => root.removeEventListener('focusin', this.onFocusIn as EventListener));
    this.roots = [];
  }

  protected onFocusIn = (e: FocusEvent): void => {
    if (this.trap.paused) return;

    const target = e.composedPath()[0];
    if (!(target instanceof Element)) return;

    if (this.containerOf(target)) {
      // Seen on the window first, if it gets that far.
      if (target === this.last && this.lastHasFocus) return;

      this.track(target as FocusableElement, e.currentTarget === window);
      this.refresh();

      return;
    }

    // The library focuses its last known control again. That is all it takes,
    // unless the control cannot take focus anymore, or is not the last one.
    if (!this.last || this.starting) return;

    const canFocus = isFocusable(this.last, this.options.tabbableOptions);
    if (canFocus && this.lastIsKnown) return;

    const next = canFocus && getTabIndex(this.last) <= 0 ? this.last : this.neighbour();
    if (!next) return;

    e.stopImmediatePropagation();
    next.focus({ preventScroll: next !== this.last || this.options.preventScroll });
  };

  protected onFocusOut = (): void => {
    const element = this.last;

    // Some browsers send this when the control is removed, too. Afterwards, it
    // is clear which of the two happened.
    queueMicrotask(() => {
      if (element && element === this.last && element.isConnected && !hasFocus(element)) this.lastHasFocus = false;
    });
  };

  protected onRemoval(): void {
    if (!this.last || this.last.isConnected || !this.lastHasFocus) return;

    this.lastHasFocus = false;

    if (!this.trap.paused && document.activeElement === document.body) this.neighbour()?.focus({ preventScroll: true });
  }

  /**
   * The control after `last`, or else the one before it.
   */
  protected neighbour(): FocusableElement | undefined {
    const current = this.containers().flatMap((container) => tabbable(container, this.options.tabbableOptions));
    const index = this.controls.indexOf(this.last!);
    const next =
      this.controls.slice(index + 1).find((control) => current.includes(control)) ??
      this.controls
        .slice(0, Math.max(index, 0))
        .reverse()
        .find((control) => current.includes(control)) ??
      current[0];
    if (next) return next;

    const { fallbackFocus } = this.options;
    const fallback = typeof fallbackFocus === 'function' ? fallbackFocus() : fallbackFocus;

    return (typeof fallback === 'string' ? document.querySelector<HTMLElement>(fallback) : fallback) ?? undefined;
  }
}

export * from 'focus-trap';
export { createFocusTrap, firstTabbable };
