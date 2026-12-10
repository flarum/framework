import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import AdminNav from '../../../../src/admin/components/AdminNav';
import { app } from '../../../../src/admin';
import m from 'mithril';

beforeAll(() => bootstrapAdmin());

describe('AdminNav', () => {
  const originalRequestAnimationFrame = window.requestAnimationFrame;
  let otherDropdown: HTMLElement;
  let navigation: HTMLElement;

  beforeAll(() => {
    app.boot();

    // The bootstrap's synchronous requestAnimationFrame never lets jQuery's animation queue settle.
    $.fx.off = true;
    window.requestAnimationFrame = ((callback: FrameRequestCallback) => setTimeout(callback, 0)) as typeof window.requestAnimationFrame;
  });

  afterAll(() => {
    $.fx.off = false;
    window.requestAnimationFrame = originalRequestAnimationFrame;
  });

  beforeEach(() => {
    otherDropdown = document.createElement('ul');
    otherDropdown.className = 'Dropdown-menu';
    otherDropdown.innerHTML = '<li class="active"></li>';

    navigation = document.createElement('div');
    navigation.id = 'admin-navigation';

    document.body.append(otherDropdown, navigation);
  });

  afterEach(() => {
    m.mount(navigation, null);
    otherDropdown.remove();
    navigation.remove();
  });

  test('it scrolls to its own active item on redraw when another dropdown precedes it', () => {
    let scrollTop = 0;
    Object.defineProperty(navigation, 'scrollTop', { get: () => scrollTop, set: (value: number) => (scrollTop = value) });

    m.mount(navigation, AdminNav);

    const items = navigation.querySelectorAll('.Dropdown-menu > li');
    items.forEach((item) => item.classList.remove('active'));
    const activeItem = items[items.length - 1];
    activeItem.classList.add('active');
    Object.defineProperty(activeItem, 'offsetTop', { value: 1000 });

    m.redraw.sync();

    expect(scrollTop).toBe(1000);
  });
});
