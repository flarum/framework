import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';
import Application from '../../../../src/common/Application';
import Component from '../../../../src/common/Component';
import { extend, override } from '../../../../src/common/extend';
import ForumApplication from '../../../../src/forum/ForumApplication';
import Logo from '../../../../src/forum/components/Logo';

// Mounting the whole app would need the rest of the page.
const mountLogos = (ForumApplication.prototype as any).mountLogos;

let home: jest.SpiedFunction<typeof app.history.home>;

const header = () => document.getElementById('home-link')!;
const phone = () => document.querySelector<HTMLElement>('.App-phoneLogo a')!;
const click = (element: Element, init: MouseEventInit = {}) =>
  element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, ...init }));

// `views/frontend/logo.blade.php`, as ThemePhoneHeaderLogoTest checks it.
const serverImage = (src: string, className: string) =>
  `<img src="${src}" alt="Acme &amp; Co" class="${className}" loading="eager" fetchpriority="high" decoding="async">`;
const serverLogo = (logo: string | null, darkModeLogo: string | null) => {
  if (!logo) return '\n        Acme &amp; Co\n    ';

  return `
        ${serverImage(logo, 'Header-logo')}
        ${darkModeLogo ? serverImage(darkModeLogo, 'Header-logo Header-logo--dark-mode') : ''}
    `;
};

const render = ({ logoUrl = null, logoDarkModeUrl = null }: { logoUrl?: string | null; logoDarkModeUrl?: string | null } = {}) => {
  app.forum.pushAttributes({ baseUrl: 'https://forum.test', title: 'Acme & Co', logoUrl, logoDarkModeUrl });

  document.body.innerHTML = `
    <div id="app" class="App App--phoneHeaderLogo">
      <div class="Header-title"><a href="https://forum.test" id="home-link">${serverLogo(logoUrl, logoDarkModeUrl)}</a></div>
      <div class="App-phoneLogo"><a href="https://forum.test">${serverLogo(logoUrl, logoDarkModeUrl)}</a></div>
    </div>`;
};
const mount = () => mountLogos.call(app);

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

beforeEach(() => {
  home = jest.spyOn(app.history, 'home').mockImplementation(() => {});
  jest.spyOn(app.store, 'find').mockImplementation(() => Promise.resolve({} as any));
});

afterEach(() => {
  [header(), phone()].forEach((link) => link && m.mount(link, null));
  jest.restoreAllMocks();
});

describe('Logo', () => {
  test.each([
    ['the title', {}],
    ['a logo', { logoUrl: '/logo.png' }],
    ['a dark logo too', { logoUrl: '/logo.png', logoDarkModeUrl: '/dark.png' }],
  ])("leaves the server's in place, with %s", (_, logos) => {
    render(logos);
    const html = document.body.innerHTML;
    const nodes = [header(), phone()].flatMap((link) => [link, ...Array.from(link.childNodes)]);

    mount();
    m.redraw.sync();

    expect(document.body.innerHTML).toBe(html);
    [header(), phone()].flatMap((link) => [link, ...Array.from(link.childNodes)]).forEach((node, i) => expect(node).toBe(nodes[i]));
  });

  test('takes over from the server once an extension changes it, with the same contents', () => {
    const { title } = Logo.prototype;
    const images = () =>
      [header(), phone()].map((link) =>
        Array.from(link.querySelectorAll('img')).map((image) => [
          image.getAttribute('src'),
          image.className,
          image.alt,
          image.getAttribute('fetchpriority'),
        ])
      );

    // Something other than what is on show.
    extend(Logo.prototype, 'title', () => {});
    render({ logoUrl: '/logo.png', logoDarkModeUrl: '/dark.png' });
    const [server, serverImage] = [images(), header().querySelector('img')];
    const links = [header(), phone()];

    mount();

    expect(header().querySelector('img')).not.toBe(serverImage);
    expect(images()).toEqual(server);
    expect([header(), phone()].every((link, i) => link === links[i])).toBe(true);

    Object.assign(Logo.prototype, { title });
  });

  test('takes over when an extension gives it a hook of its own', () => {
    const oncreate = jest.fn();
    Logo.prototype.oncreate = oncreate;
    render();

    mount();

    expect(oncreate).toHaveBeenCalledTimes(2);
    delete (Logo.prototype as Partial<Logo>).oncreate;
  });

  test.each([
    ['the title', {}, 'SPAN'],
    ['a logo', { logoUrl: '/logo.png' }, 'IMG'],
  ])('gives extensions an element to work with, with %s', (_, logos, tag) => {
    const tags: string[] = [];
    Logo.prototype.oncreate = function (this: Logo, vnode: any) {
      Component.prototype.oncreate.call(this, vnode);
      tags.push(this.element.tagName);
    };
    render(logos);

    mount();

    expect(tags).toEqual([tag, tag]);
    delete (Logo.prototype as Partial<Logo>).oncreate;
  });

  test('takes over when an extension gives it a getter, which needs its attrs', () => {
    Object.defineProperty(Logo.prototype, 'compact', { configurable: true, get: (): boolean => (undefined as any).phone });
    render();
    const text = header().firstChild;

    expect(mount).not.toThrow();

    expect(header().firstChild).not.toBe(text);
    delete (Logo.prototype as any).compact;
  });

  test("leaves a theme's own .App-phoneLogo alone while the logo is in the menu", () => {
    render();
    document.getElementById('app')!.className = 'App';

    mount();

    expect(click(phone())).toBe(true);
    expect(click(header())).toBe(false);
    expect(home).toHaveBeenCalledTimes(1);
  });

  test.each([
    ['header', header],
    ['phone header', phone],
  ])('goes home from the %s once, unless the click is for the browser', (_, link) => {
    render();
    mount();

    expect(click(link(), { ctrlKey: true })).toBe(true);
    expect(click(link(), { metaKey: true })).toBe(true);
    expect(click(link(), { button: 1 })).toBe(true);
    expect(home).not.toHaveBeenCalled();

    expect(click(link())).toBe(false);
    expect(home).toHaveBeenCalledTimes(1);
  });

  test('a tap on the phone header counts as a click on #home-link', () => {
    render();
    const listener = jest.fn();
    header().addEventListener('click', listener);
    mount();

    click(phone());

    expect(listener).toHaveBeenCalledTimes(1);
  });

  test('a tap on the phone header counts as a click on the #home-link an extension replaced', () => {
    render();
    mount();
    const listener = jest.fn((e: Event) => e.preventDefault());
    const link = header().cloneNode(true);
    header().replaceWith(link);
    link.addEventListener('click', listener);

    click(phone());

    expect(listener).toHaveBeenCalledTimes(1);
    expect(home).not.toHaveBeenCalled();
  });

  test("an extension that takes over #home-link's clicks takes over the phone header's", () => {
    render();
    mount();
    const takeOver = (e: Event) => {
      if (!(e.target as Element).closest('#home-link')) return;
      e.preventDefault();
      e.stopImmediatePropagation();
    };
    document.addEventListener('click', takeOver, true);

    expect(click(phone())).toBe(false);
    document.removeEventListener('click', takeOver, true);

    expect(home).not.toHaveBeenCalled();
  });

  test('extensions can change it in both places, or only on phones', () => {
    const { view, title } = Logo.prototype;

    override(Logo.prototype, 'title', (original: () => any) => [original(), <sup>beta</sup>]);
    override(Logo.prototype, 'view', function (this: Logo, original: () => any) {
      return this.attrs.phone ? <b>A</b> : original();
    });
    const goHome = jest.fn();
    extend(ForumApplication.prototype, 'goHome', goHome);
    render();
    mount();

    expect(header().innerHTML).toBe('<span>Acme &amp; Co</span><sup>beta</sup>');
    expect(phone().innerHTML).toBe('<b>A</b>');

    click(phone());
    expect(goHome).toHaveBeenCalledTimes(1);

    Object.assign(Logo.prototype, { view, title });
  });
});
