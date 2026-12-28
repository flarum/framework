import { createFocusTrap as _createFocusTrap, type FocusTrap, type Options } from 'focus-trap';
import { focusable, isFocusable, tabbable, type FocusableElement } from 'tabbable';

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
 * When the trap ends, focus returns to where it was before, unless a click outside
 * ended it and gave focus to something else, such as an input. Set `setReturnFocus`
 * to change this.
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

// Not `instanceof`, as the element may be in the document of an iframe.
const shadowRootOf = (node: Node): ShadowRoot | null => {
  const root = node.getRootNode();

  return 'host' in root ? (root as ShadowRoot) : null;
};

const isWithin = (element: Element, ancestor: Node): boolean => {
  for (let node: Element | undefined = element; node; node = shadowRootOf(node)?.host) {
    if (ancestor.contains(node)) return true;
  }

  return false;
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

  protected document: Document;

  /** The control in the trap that had focus last. */
  protected last: FocusableElement | null = null;

  /** Whether `last` still had focus when we last heard of it. */
  protected lastHasFocus = false;

  /** Whether the library knows about `last`, too. */
  protected lastIsKnown = false;

  /** The controls around `last`, from before it went away. */
  protected order: FocusableElement[] = [];

  /** Lists of controls to take `order` from, until the content changes. */
  protected orders: FocusableElement[][] = [];

  /** The shadow roots around `last`. Focus moving within one is not seen outside it. */
  protected roots: ShadowRoot[] = [];

  /** Whether the library has yet to set the initial focus. */
  protected starting = false;

  protected endedByClick = false;

  protected observer = new MutationObserver((mutations) => this.onMutation(mutations));

  /** Makes the library list the controls again. */
  protected refresh: () => void;

  constructor(
    protected elements: Containers,
    protected options: Options
  ) {
    const { initialFocus, clickOutsideDeactivates, onUnpause } = options;

    this.document = options.document ?? document;

    this.trap = _createFocusTrap(elements, {
      setReturnFocus: (previous) => (this.endedByClick && this.hasFocusOutside() ? false : previous),
      ...options,
      // The library also asks for this when the focused control is removed, which
      // would take the reader back to the start.
      initialFocus: () => {
        if (this.last && !this.starting) return false;
        this.starting = false;

        return typeof initialFocus === 'function' ? initialFocus() : initialFocus;
      },
      clickOutsideDeactivates: (e) => {
        const deactivates = typeof clickOutsideDeactivates === 'function' ? clickOutsideDeactivates(e) : !!clickOutsideDeactivates;
        // The library asks again on `click`, but that does not end the trap.
        if (e.type !== 'click') this.endedByClick = deactivates;

        return deactivates;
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
      this.orders = [];

      return updateContainerElements.call(this.trap, containerElements);
    };

    this.refresh = () => {
      try {
        updateContainerElements.call(this.trap, this.elements);
      } catch {
        // There is nothing to Tab to and no fallback, but `last` can take focus.
      }
    };
  }

  protected start(): void {
    this.starting = true;
    this.endedByClick = false;

    // On the window, so that they run before the trap's own listener.
    this.document.defaultView!.addEventListener('focusin', this.onFocusIn, true);
    this.document.defaultView!.addEventListener('focusout', this.onFocusOut, true);

    // A control that already has focus gets no event.
    const element = this.focusedElement();
    if (element && this.isInTrap(element)) this.track(element, false);
  }

  protected stop(): void {
    this.document.defaultView?.removeEventListener('focusin', this.onFocusIn, true);
    this.document.defaultView?.removeEventListener('focusout', this.onFocusOut, true);
    this.unwatch();
    this.last = null;
    this.lastHasFocus = false;
    this.order = [];
    this.orders = [];
  }

  protected containers(): Element[] {
    return [this.elements]
      .flat()
      .map((element) => (typeof element === 'string' ? this.document.querySelector(element) : element))
      .filter((element): element is HTMLElement | SVGElement => !!element);
  }

  protected isInTrap(element: Element): boolean {
    return element.isConnected && this.containers().some((container) => isWithin(element, container));
  }

  protected canFocus(element: FocusableElement): boolean {
    return this.isInTrap(element) && isFocusable(element, this.options.tabbableOptions);
  }

  protected focusedElement(): FocusableElement | null {
    let element = this.document.activeElement;
    while (element?.shadowRoot?.activeElement) element = element.shadowRoot.activeElement;

    return element as FocusableElement | null;
  }

  protected hasFocusOutside(): boolean {
    const element = this.focusedElement();

    return !!element && element !== this.document.body && !this.isInTrap(element);
  }

  protected track(element: FocusableElement, isKnown: boolean): void {
    this.unwatch();
    this.last = element;
    this.lastHasFocus = true;
    this.lastIsKnown = isKnown;
    this.order = this.orderAround(element);

    for (let root = shadowRootOf(element); root; root = shadowRootOf(root.host)) this.roots.push(root);

    this.roots.forEach((root) => root.addEventListener('focusin', this.onFocusIn as EventListener));
    [...this.containers(), ...this.roots].forEach((node) => this.observer.observe(node, { childList: true, subtree: true }));
  }

  protected unwatch(): void {
    if (this.observer.takeRecords().length) this.orders = [];
    this.observer.disconnect();
    this.roots.forEach((root) => root.removeEventListener('focusin', this.onFocusIn as EventListener));
    this.roots = [];
  }

  /**
   * The tab order, or the order in the document for an element Tab skips. Looking
   * through a long dialog is slow, so this uses the lists we have if it can.
   */
  protected orderAround(element: FocusableElement): FocusableElement[] {
    const known = this.orders.find((order) => order.includes(element));
    if (known) return known;

    this.orders = [this.list(tabbable)];
    if (!this.orders[0].includes(element)) this.orders.push(this.list(focusable));

    return this.orders[this.orders.length - 1];
  }

  protected list(find: typeof tabbable): FocusableElement[] {
    return this.containers().flatMap((container) => find(container, this.options.tabbableOptions));
  }

  protected onFocusIn = (e: FocusEvent): void => {
    if (this.trap.paused) return;

    const target = e.composedPath()[0] as FocusableElement;
    const isSeenByLibrary = e.currentTarget === this.document.defaultView;
    if (target.nodeType !== Node.ELEMENT_NODE) return;

    if (this.isInTrap(target)) {
      // Seen on the window first, if it gets that far.
      if (target !== this.last || !this.lastHasFocus) this.track(target, isSeenByLibrary);

      return;
    }

    if (!this.last || this.starting) return;

    const canFocus = this.canFocus(this.last);

    // The library focuses its last known control again.
    if (canFocus && this.lastIsKnown && isSeenByLibrary) {
      this.refresh();

      return;
    }

    const next = canFocus && this.last.tabIndex <= 0 ? this.last : this.neighbour();
    if (!next) return;

    e.stopImmediatePropagation();
    next.focus({ preventScroll: next !== this.last || this.options.preventScroll });
  };

  protected onFocusOut = (): void => {
    const element = this.last;

    // Some browsers send this when the control is removed, too. Afterwards, it
    // is clear which of the two happened.
    queueMicrotask(() => {
      this.onMutation(this.observer.takeRecords());

      if (element && element === this.last && this.focusedElement() !== element) this.lastHasFocus = false;
    });
  };

  protected onMutation(mutations: MutationRecord[]): void {
    if (!mutations.length) return;

    this.orders = [];

    const last = this.last;
    if (!last || !this.lastHasFocus || this.focusedElement() === last) return;
    if (!mutations.some(({ removedNodes }) => Array.from(removedNodes).some((node) => isWithin(last, node)))) return;

    this.lastHasFocus = false;

    if (!this.trap.paused && this.document.activeElement === this.document.body) {
      (this.canFocus(last) ? last : this.neighbour())?.focus({ preventScroll: true });
    }
  }

  /**
   * The control after `last`, or else the one before it.
   */
  protected neighbour(): FocusableElement | undefined {
    const current = this.list(tabbable);
    const index = this.order.indexOf(this.last!);
    const nearest = [...this.order.slice(index + 1), ...this.order.slice(0, Math.max(index, 0)).reverse()];
    const next = nearest.find((control) => control !== this.last && current.includes(control)) ?? current[0];
    if (next) return next;

    const { fallbackFocus } = this.options;
    const fallback = typeof fallbackFocus === 'function' ? fallbackFocus() : fallbackFocus;

    return (typeof fallback === 'string' ? this.document.querySelector<HTMLElement>(fallback) : fallback) ?? undefined;
  }
}

export * from 'focus-trap';
export { createFocusTrap, firstTabbable };
