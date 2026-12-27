import floatMenus from '../../../../src/admin/components/resource/floatMenus';

describe('floatMenus', () => {
  // MutationObserver callbacks run as microtasks.
  const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
  let teardown: () => void;
  let dropdowns: HTMLElement[];
  let menus: HTMLElement[];

  beforeEach(() => {
    const container = document.createElement('div');
    container.innerHTML = '<div class="Dropdown"><button class="Dropdown-toggle"></button><ul class="Dropdown-menu"></ul></div>'.repeat(2);
    document.body.appendChild(container);
    dropdowns = [...container.querySelectorAll<HTMLElement>('.Dropdown')];
    menus = [...container.querySelectorAll<HTMLElement>('.Dropdown-menu')];
    teardown = floatMenus(container);
  });

  const positions = () => menus.map((menu) => menu.style.position);

  test('only the open menu is fixed, until it closes or the table is removed', async () => {
    dropdowns[0].classList.add('open');
    await settle();
    expect(positions()).toEqual(['fixed', '']);

    dropdowns[1].classList.add('open');
    await settle();
    expect(positions()).toEqual(['', 'fixed']);

    dropdowns[1].classList.remove('open');
    await settle();
    expect(positions()).toEqual(['', '']);

    dropdowns[1].classList.add('open');
    await settle();
    teardown();
    expect(positions()).toEqual(['', '']);
  });

  test("a phone's menu sheet, already fixed, is left alone", async () => {
    Object.assign(menus[0].style, { position: 'fixed', top: '7px' });

    dropdowns[0].classList.add('open');
    await settle();
    dropdowns[0].classList.remove('open');
    await settle();

    expect(menus[0].style.top).toBe('7px');
    teardown();
  });
});
