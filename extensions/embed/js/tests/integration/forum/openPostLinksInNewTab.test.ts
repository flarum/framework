import openPostLinksInNewTab from '../../../src/forum/openPostLinksInNewTab';

let targetWhenHandled: string | undefined;

beforeAll(() => {
  openPostLinksInNewTab();
});

beforeEach(() => {
  targetWhenHandled = undefined;
});

afterEach(() => {
  document.body.innerHTML = '';
});

function click(html: string, selector = 'a'): HTMLAnchorElement {
  document.body.innerHTML = `<article>${html}</article>`;

  const link = document.querySelector('a')!;

  document.querySelector('article')!.addEventListener('click', (e) => {
    targetWhenHandled = link.target;
    e.preventDefault();
  });

  document.querySelector(selector)!.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

  return link;
}

const post = (link: string) => `<div class="Post-body"><p>${link}</p></div>`;

describe('openPostLinksInNewTab', () => {
  it.each([
    ['a user mention', '<a class="UserMention" href="/u/admin">@admin</a>'],
    ['a post mention', '<a class="PostMention" href="/d/1/2">admin</a>'],
    ['a tag mention', '<a class="TagMention" href="/t/general">General</a>'],
    ['a link to the forum', '<a class="UrlLink UrlLink--internal" target="_self" href="/d/5">internal</a>'],
    ['an external link', '<a class="UrlLink" href="https://example.com/">external</a>'],
  ])('opens %s in a new tab', (_, link) => {
    expect(click(post(link)).target).toBe('_blank');
  });

  it("sets the target before the post's own click handlers run", () => {
    click(post('<a class="UserMention" href="/u/admin">@admin</a>'));

    expect(targetWhenHandled).toBe('_blank');
  });

  it('handles a click on an element inside the link', () => {
    expect(click(post('<a href="https://example.com/"><b>bold</b></a>'), 'b').target).toBe('_blank');
  });

  it.each([
    ['an anchor on the same page', '<a href="#footnote">1</a>'],
    ['an email address', '<a href="mailto:a@example.com">mail</a>'],
    ['an anchor without an address', '<a>nothing</a>'],
  ])('leaves %s alone', (_, link) => {
    expect(click(post(link)).target).toBe('');
  });

  it('leaves links outside a post alone', () => {
    expect(click('<a href="/u/admin">admin</a>').target).toBe('');
  });
});
