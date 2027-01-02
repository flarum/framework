/**
 * Position an open dropdown menu in `container` as `fixed`, because a container that scrolls sideways
 * also clips its menus vertically. Returns the teardown.
 */
export default function floatMenus(container: HTMLElement): () => void {
  const properties = ['position', 'margin', 'top', 'bottom', 'left', 'right'];
  let open: { dropdown: HTMLElement; toggle: HTMLElement; menu: HTMLElement } | null = null;

  const place = () => {
    if (!open) return;

    const { toggle, menu } = open;
    const rect = toggle.getBoundingClientRect();
    const width = menu.offsetWidth;
    const height = menu.offsetHeight;

    const up = menu.classList.contains('Dropdown-menu--top') && rect.top >= height;
    const right = menu.classList.contains('Dropdown-menu--right') || rect.left + width > window.innerWidth;

    Object.assign(menu.style, {
      position: 'fixed',
      margin: '0',
      top: `${up ? rect.top - height : rect.bottom}px`,
      bottom: 'auto',
      left: `${right ? Math.max(0, rect.right - width) : rect.left}px`,
      right: 'auto',
    });
  };

  const reset = () => {
    if (open) properties.forEach((property) => open!.menu.style.removeProperty(property));
    open = null;
  };

  const show = (dropdown: HTMLElement) => {
    const menu = dropdown.querySelector<HTMLElement>(':scope > .Dropdown-menu');
    const toggle = dropdown.querySelector<HTMLElement>(':scope > .Dropdown-toggle');

    reset();

    // Core's phone sheets are `fixed` already.
    if (!menu || !toggle || getComputedStyle(menu).position === 'fixed') return;

    open = { dropdown, toggle, menu };
    place();
  };

  // The observer runs after the `shown.bs.dropdown` handlers, where core's Dropdown picks the direction.
  const observer = new MutationObserver((records) => {
    records.forEach((record) => {
      const dropdown = record.target as HTMLElement;

      if (!dropdown.classList.contains('Dropdown')) return;

      const wasOpen = /(^|\s)open(\s|$)/.test(record.oldValue ?? '');
      const isOpen = dropdown.classList.contains('open');

      if (!wasOpen && isOpen) show(dropdown);
      else if (!isOpen && open?.dropdown === dropdown) reset();
    });
  });

  observer.observe(container, { subtree: true, attributes: true, attributeFilter: ['class'], attributeOldValue: true });

  window.addEventListener('scroll', place, true);
  window.addEventListener('resize', place);

  return () => {
    reset();
    observer.disconnect();
    window.removeEventListener('scroll', place, true);
    window.removeEventListener('resize', place);
  };
}
