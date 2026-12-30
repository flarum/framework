import $ from 'jquery';
import selectedText from '../../../../src/forum/utils/selectedText';

// jsdom has no innerText. The helper reads it from a detached clone, where it
// is the same as textContent.
beforeAll(() => {
  Object.defineProperty(HTMLElement.prototype, 'innerText', {
    configurable: true,
    get() {
      return this.textContent;
    },
  });
});

function postBody(html: string) {
  document.body.innerHTML = `<div class="Post-body">${html}</div>`;

  return $(document.body).find('.Post-body');
}

function select(range: (range: Range) => void) {
  const selection = window.getSelection()!;
  const created = document.createRange();

  range(created);
  selection.removeAllRanges();
  selection.addRange(created);
}

function quote(html: string): string {
  const $body = postBody(html);

  select((range) => range.selectNodeContents($body[0]));

  return selectedText($body);
}

const URL = 'https://discuss.flarum.org/d/38941-friendsofflarum-move-posts/44';

// What the server renders for a bare link to a discussion on the forum:
// Formatter::getDiscussionLinkTemplate(). Keep in step with it.
const label = (href: string, inner: string) =>
  `<a href="${href}" rel="noopener" target="_self" class="UrlLink UrlLink--internal UrlLink--discussion">${inner}</a>`;

const favicon = '<img src="https://discuss.flarum.org/assets/favicon.png" class="UrlLink-favicon" alt="" aria-hidden="true">';
const discussion = '<span class="UrlLink-discussion">#38941</span>';
const post = '<span class="UrlLink-post"><i class="icon fas fa-comment UrlLink-postIcon" aria-hidden="true"></i>44</span>';

describe('selectedText', () => {
  describe('a link to a discussion, shown as a label', () => {
    test('is quoted as the address the writer pasted', () => {
      expect(quote(`<p>I’ve already created a GitHub : ${label(URL, favicon + discussion + post)}</p>`)).toBe(
        `I’ve already created a GitHub : ${URL}`
      );
    });

    test('is quoted as the address when it has no favicon or post number', () => {
      expect(quote(`<p>See ${label('https://discuss.flarum.org/d/38941-friendsofflarum-move-posts', discussion)}</p>`)).toBe(
        'See https://discuss.flarum.org/d/38941-friendsofflarum-move-posts'
      );
    });

    test('is quoted as the address whatever else the label holds', () => {
      const card = `<div class="UrlCard-title">Move posts</div><p class="UrlCard-excerpt">An extension that moves posts between discussions.</p>`;

      // In a div: block content inside a link inside a paragraph is split into
      // several links by the HTML parser.
      expect(quote(`<div>${label(URL, favicon + card)}</div>`)).toBe(URL);
    });

    test('is quoted as the address when the selection only reaches into the label', () => {
      const $body = postBody(`<p>Look at ${label(URL, favicon + discussion + post)}</p>`);
      const text = $body.find('p')[0].firstChild!;
      const partial = $body.find('.UrlLink-discussion')[0].firstChild!;

      select((range) => {
        range.setStart(text, 0);
        range.setEnd(partial, 3);
      });

      expect(selectedText($body)).toBe(`Look at ${URL}`);
    });

    test('is quoted with the address exactly as it is, not parsed as HTML', () => {
      // `&copy` without a semicolon is still an entity to the HTML parser.
      const href = 'https://discuss.flarum.org/d/38941?a=1&copy=2';

      expect(quote(`<p>${label(href, discussion)}</p>`)).toBe(href);
    });
  });

  describe('mention icons are decorative', () => {
    const crest = '<img class="icon IconImage" src="https://example.com/crest.webp" alt="">';

    test('a group mention keeps its name without quoting its icon as an image', () => {
      expect(quote(`<p>Hello <span class="GroupMention"><span class="GroupMention-name">@Fans</span>${crest}</span></p>`)).toBe('Hello @Fans');
    });

    test('a selection entirely inside a mention also omits its icon', () => {
      const $body = postBody(`<p><span class="GroupMention"><span class="GroupMention-name">@Fans</span>${crest}</span></p>`);
      select((range) => range.selectNodeContents($body.find('.GroupMention')[0]));

      expect(selectedText($body)).toBe('@Fans');
    });

    test('a tag mention keeps its link without quoting its icon as an image', () => {
      expect(
        quote(`<p>See <a href="https://example.com/t/lions" class="TagMention"><span class="TagMention-text">${crest}Lions</span></a></p>`)
      ).toBe('See [Lions](https://example.com/t/lions)');
    });
  });

  describe('a link an extension marks as showing something else for a bare address', () => {
    const href = 'https://example.com/packages/1?a=1&copy=2';
    const card = `<a href="${href}" class="Card" data-bare-url><img src="https://example.com/icon.png"><span class="Card-title">A title</span> <span>1,234 downloads</span></a>`;

    test('is quoted as the address', () => {
      expect(quote(`<p>before ${card} after</p>`)).toBe(`before ${href} after`);
    });

    test('is quoted as the address in a spoiler', () => {
      expect(quote(`<p>x <span class="spoiler" data-spoiler>${card}</span></p>`)).toBe(`x >!${href}!<`);
      expect(quote(`<details class="spoiler"><p>${card}</p></details>`)).toBe(`>! ${href}\n`);
    });

    test.each([
      ['on its own', card, href],
      ['in an inline spoiler', `<span class="spoiler" data-spoiler>${card}</span>`, `>!${href}!<`],
      ['for a discussion label', label(URL, favicon + discussion + post), URL],
    ])('is quoted as the address when all its text is selected from inside it, %s', (_, html, expected) => {
      const $body = postBody(`<p>${html}</p>`);
      const spans = $body.find('a > span');

      select((range) => {
        range.setStart(spans[0].firstChild!, 0);
        range.setEnd(spans[1].lastChild!, spans[1].lastChild!.textContent!.length);
      });

      expect(selectedText($body)).toBe(expected);
    });

    test('is quoted as the words selected when only some of its text is', () => {
      const $body = postBody(`<p>${card}</p>`);
      const title = $body.find('.Card-title')[0].firstChild!;

      select((range) => {
        range.setStart(title, 2);
        range.setEnd(title, 7);
      });

      expect(selectedText($body)).toBe('title');
    });

    test('keeps its text when it has no address', () => {
      expect(quote('<p><a data-bare-url>words</a></p>')).toBe('[words]()');
    });
  });

  describe('text from the post is quoted as text, never parsed as HTML', () => {
    // What the server renders for `[<img src=x onerror=…>](https://example.com)`:
    // the link text is escaped.
    const markup = '&lt;img src=x onerror=&quot;window.quoted = 1&quot;&gt;';
    const tag = '<img src=x onerror="window.quoted = 1">';

    test('a link whose text looks like a tag', () => {
      expect(quote(`<p>Interesting link: <a href="https://example.com/" class="UrlLink">${markup}</a> worth a read.</p>`)).toBe(
        `Interesting link: [${tag}](https://example.com/) worth a read.`
      );
    });

    test('a link whose text looks like an entity', () => {
      expect(quote('<p><a href="https://example.com/" class="UrlLink">AT&amp;amp;T</a></p>')).toBe('[AT&amp;T](https://example.com/)');
    });

    test('an image whose address looks like it holds an entity', () => {
      expect(quote('<p><img src="https://example.com/a.png?x=1&amp;copy;y"></p>')).toBe('![](https://example.com/a.png?x=1&copy;y)');
    });

    test('an emoji whose shortcode looks like a tag', () => {
      expect(quote(`<p>Nice <img class="emoji" alt="${markup}" src="https://example.com/tada.png"></p>`)).toBe(`Nice ${tag}`);
    });
  });

  describe('anything else is quoted as before', () => {
    test('an internal link with words of its own stays a Markdown link', () => {
      expect(quote(`<p><a href="${URL}" class="UrlLink UrlLink--internal">the move posts thread</a></p>`)).toBe(`[the move posts thread](${URL})`);
    });

    test('an external link stays a Markdown link', () => {
      expect(quote('<p><a href="https://example.com/page" class="UrlLink">a page</a></p>')).toBe('[a page](https://example.com/page)');
    });

    test('an image stays a Markdown image', () => {
      expect(quote('<p><img src="https://example.com/cat.png" alt="a cat"></p>')).toBe('![](https://example.com/cat.png)');
    });

    test('an emoji becomes its shortcode', () => {
      expect(quote('<p>Nice <img class="emoji" alt=":tada:" src="https://example.com/tada.png"></p>')).toBe('Nice :tada:');
    });
  });
});

describe('spoilers', () => {
  // What the markdown extension renders: see its ispoiler template and
  // Litedown's block spoiler. Keep in step with them.
  const inline = (inner: string) => `<span class="spoiler" data-spoiler="" onclick="removeAttribute('class')">${inner}</span>`;
  const revealed = (inner: string) => `<span data-spoiler="" onclick="removeAttribute('class')">${inner}</span>`;
  const block = (inner: string) => `<details class="spoiler">${inner}</details>`;

  test('an inline spoiler stays a spoiler', () => {
    expect(quote(`<p>before ${inline('secret')} after</p>`)).toBe('before >!secret!< after');
  });

  test('a revealed inline spoiler stays a spoiler', () => {
    expect(quote(`<p>before ${revealed('secret')} after</p>`)).toBe('before >!secret!< after');
  });

  test('a block spoiler stays a spoiler', () => {
    expect(quote(block('<p>one</p>\n\n<p>two</p>'))).toBe('>! one\n>! \n>! two\n');
  });

  test('a literal !< does not close the spoiler', () => {
    expect(quote(`<p>${inline('a !&lt; b')}</p>`)).toBe('>!a !\\< b!<');
    expect(quote(`<p>${inline('<em>wow!</em>&lt;3 secret')}</p>`)).toBe('>!wow!\\<3 secret!<');
    expect(quote(block('<p><strong>a!</strong>&lt;b</p>'))).toBe('>! a!\\<b\n');
    expect(quote(block('<p>a !&lt; b</p>'))).toBe('>! a !\\< b\n');
  });

  test('a backslash at the end does not escape the closing marker', () => {
    expect(quote(`<p>a ${inline('C:\\')} b</p>`)).toBe('a >!C:\\\\!< b');
    expect(quote(block('<p>C:\\</p>'))).toBe('>! C:\\\\\n');
  });

  test('an inline spoiler is not turned into a block spoiler when it starts a line', () => {
    // ">!" at the start of a line opens a block spoiler unless the inline
    // spoiler closes on that line with no ">" before it.
    expect(quote(`<p>${inline('2 &gt; 1')} public</p>`)).toBe('>!2 \\> 1!< public');
    expect(quote(`<p>first</p>\n<p>${inline('2 &gt; 1')} public</p>`)).toBe('first\n>!2 \\> 1!< public');
    expect(quote(`<p>${inline('one\ntwo')} public</p>`)).toBe('>!one two!< public');
  });

  test('keeps images, emoji and links', () => {
    expect(
      quote(
        `<p>${inline('<img src="https://example.com/a.png"> <img class="emoji" alt="😀" src="e.png"> <a href="https://example.com/">site</a>')}</p>`
      )
    ).toBe('>!![](https://example.com/a.png) 😀 [site](https://example.com/)!<');
    expect(quote(block('<p><img src="https://example.com/a.png"></p>'))).toBe('>! ![](https://example.com/a.png)\n');
  });

  test('an inline spoiler that starts with a link is not read as an image', () => {
    expect(quote(`<p>x ${inline('<a href="https://example.com/">site</a>')} y</p>`)).toBe('x >! [site](https://example.com/)!< y');
  });

  test('a spoiler inside a link stays a spoiler', () => {
    expect(quote(`<p>see <a href="https://example.com/">${inline('x')}</a></p>`)).toBe('see [>!x!<](https://example.com/)');
    expect(quote(`<p><a href="https://example.com/">a ${revealed('b')}</a></p>`)).toBe('[a >!b!<](https://example.com/)');
  });

  test('a selection that only reaches into a spoiler keeps the part it takes hidden', () => {
    const $body = postBody(`<p>before ${inline('secret')} after</p>`);
    const text = $body.find('p')[0].firstChild!;
    const secret = $body.find('.spoiler')[0].firstChild!;

    select((range) => {
      range.setStart(text, 0);
      range.setEnd(secret, 3);
    });

    expect(selectedText($body)).toBe('before >!sec!<');
  });

  describe('a selection entirely inside a spoiler stays hidden', () => {
    test('a word in an inline spoiler', () => {
      const $body = postBody(`<p>before ${inline('top secret')} after</p>`);
      const secret = $body.find('.spoiler')[0].firstChild!;

      select((range) => {
        range.setStart(secret, 4);
        range.setEnd(secret, 10);
      });

      expect(selectedText($body)).toBe('>!secret!<');
    });

    test('a word in a revealed inline spoiler', () => {
      const $body = postBody(`<p>before ${revealed('top secret')} after</p>`);
      const secret = $body.find('[data-spoiler]')[0].firstChild!;

      select((range) => {
        range.setStart(secret, 4);
        range.setEnd(secret, 10);
      });

      expect(selectedText($body)).toBe('>!secret!<');
    });

    test('all of an inline spoiler holding a link', () => {
      const $body = postBody(`<p>${inline('a <a href="https://example.com/">site</a>')}</p>`);

      select((range) => range.selectNodeContents($body.find('.spoiler')[0]));

      expect(selectedText($body)).toBe('>!a [site](https://example.com/)!<');
    });

    test('a word in a link in an inline spoiler', () => {
      const $body = postBody(`<p>${inline('a <a href="https://example.com/">site</a>')}</p>`);
      const site = $body.find('a')[0].firstChild!;

      select((range) => {
        range.setStart(site, 0);
        range.setEnd(site, 2);
      });

      expect(selectedText($body)).toBe('>!si!<');
    });

    test('all the text of an opened block spoiler', () => {
      const $body = postBody(block('<p>one</p>\n\n<p>two</p>'));

      select((range) => range.selectNodeContents($body.find('details')[0]));

      expect(selectedText($body)).toBe('>! one\n>! \n>! two\n');
    });

    test('a word in an opened block spoiler', () => {
      const $body = postBody(block('<p>one two</p>'));
      const text = $body.find('p')[0].firstChild!;

      select((range) => {
        range.setStart(text, 4);
        range.setEnd(text, 7);
      });

      expect(selectedText($body)).toBe('>! two\n');
    });

    test('text escaped as in any other spoiler', () => {
      const $body = postBody(`<p>${inline('a !&lt; 2 &gt; C:\\')}</p>`);

      select((range) => range.selectNodeContents($body.find('.spoiler')[0]));

      expect(selectedText($body)).toBe('>!a !\\< 2 \\> C:\\\\!<');
    });
  });

  test('a backslash just before a spoiler does not escape its opening marker', () => {
    expect(quote(`<p>C:\\${inline('secret')}</p>`)).toBe('C:\\\\>!secret!<');
    expect(quote(`<p><em>C:\\</em>${inline('secret')}</p>`)).toBe('C:\\\\>!secret!<');
    expect(quote(`<p>C:\\\\${inline('secret')}</p>`)).toBe('C:\\\\>!secret!<');
    expect(quote(`<p><a href="https://example.com/">C:\\${inline('x')}</a></p>`)).toBe('[C:\\\\>!x!<](https://example.com/)');
  });

  test('a spoiler inside a spoiler is written back once, not escaped as text', () => {
    expect(quote(block(`<p>a ${inline('b')} c</p>`))).toBe('>! a >!b!< c\n');
    expect(quote(block(`<p>a <a href="https://example.com/">${inline('C:\\')}</a></p>`))).toBe('>! a [>!C:\\\\!<](https://example.com/)\n');

    const $body = postBody(block(`<p>a ${inline('b')} c</p>`));
    select((range) => range.selectNodeContents($body.find('p')[0]));

    expect(selectedText($body)).toBe('>! a >!b!< c\n');
  });

  test('a backslash run split across formatting counts as one run', () => {
    expect(quote(`<p><em>\\</em><strong>\\</strong>${inline('secret')}</p>`)).toBe('\\\\>!secret!<');
    expect(quote(`<p><em>\\</em><strong>\\\\</strong>${inline('secret')}</p>`)).toBe('\\\\\\\\>!secret!<');
  });

  test('an inline spoiler inside an inline spoiler does not close it early', () => {
    expect(quote(`<p>before ${inline(`outer <a href="https://example.com/">${inline('inner')}</a> tail`)} after</p>`)).toBe(
      'before >!outer [inner](https://example.com/) tail!< after'
    );

    const $body = postBody(`<p>${inline(`a ${inline('b')} c`)}</p>`);
    select((range) => range.selectNodeContents($body.find('.spoiler')[0]));

    expect(selectedText($body)).toBe('>!a b c!<');
  });

  test('a selection inside a spoiler with no text in it is not quoted', () => {
    const $body = postBody(`<p>${inline('<img class="icon IconImage" src="https://example.com/crest.webp" alt="">')}</p>`);
    select((range) => range.selectNodeContents($body.find('.spoiler')[0]));

    expect(selectedText($body)).toBe('');
  });

  test('a spoiler around the whole post body is not one the selection is in', () => {
    document.body.innerHTML = `<details class="spoiler"><div class="Post-body"><p>public</p></div></details>`;
    const $body = $(document.body).find('.Post-body');

    select((range) => range.selectNodeContents($body.find('p')[0]));

    expect(selectedText($body)).toBe('public');
  });
});

describe('a selection that runs past the post body', () => {
  // As CommentPost renders a post: the side comes first, and the controls are
  // buttons, whose text cannot be selected (Button.less), and a closed menu.
  const post = (id: string, html: string) =>
    `<div class="PostStream-item" id="${id}"><article class="CommentPost Post"><div class="Post-container">` +
    `<div class="Post-side"></div><div class="Post-main">` +
    `<header class="Post-header"><a class="username">${id}</a></header>` +
    `<div class="Post-body">${html}</div>` +
    `<aside class="Post-actions"><ul><li><button class="Button">Reply</button></li><li><button class="Button">Like</button></li>` +
    `<li><ul class="Dropdown-menu" style="display: none"><li><a>Edit</a></li></ul></li></ul></aside>` +
    `</div></div></article></div>`;

  function posts() {
    document.body.innerHTML =
      '<style>.Button { user-select: none; }</style>' +
      `<div class="PostStream">${post('first', '<p>One.</p><p>Last one.</p>')}${post('second', '<p>Two.</p>')}` +
      '<div class="PostStream-item"><div class="ReplyPlaceholder"><div class="Post-container"><div class="Post-side"></div>' +
      '<div class="Post-main">Write a reply...</div></div></div></div></div>';

    return {
      $first: $(document.body).find('#first .Post-body'),
      $second: $(document.body).find('#second .Post-body'),
    };
  }

  // Chrome ends a triple click on the last paragraph at the next place a
  // selection can start, past the controls.
  test("quotes a triple click on a post's last paragraph, which Chrome ends in the next post", () => {
    const { $first } = posts();

    select((range) => {
      range.setStart($first.find('p')[1].firstChild!, 0);
      range.setEnd(document.querySelector('#second .Post-container')!, 0);
    });

    expect(selectedText($first)).toBe('Last one.');
  });

  test("quotes a triple click on the last post's last paragraph, which Chrome ends in the reply placeholder", () => {
    const { $second } = posts();

    select((range) => {
      range.setStart($second.find('p')[0].firstChild!, 0);
      range.setEnd(document.querySelector('.ReplyPlaceholder .Post-side')!, 0);
    });

    expect(selectedText($second)).toBe('Two.');
  });

  // With a footer, such as one saying who liked the post, Chrome ends it at
  // the start of the footer's text instead.
  test("quotes a triple click on the last paragraph of a post with a footer, which Chrome ends at the footer's start", () => {
    const { $first } = posts();
    document
      .querySelector('#first .Post-actions')!
      .insertAdjacentHTML('afterend', '<footer class="Post-footer"><ul><li>You like this.</li></ul></footer>');

    select((range) => {
      range.setStart($first.find('p')[1].firstChild!, 0);
      range.setEnd(document.querySelector('#first .Post-footer li')!.firstChild!, 0);
    });

    expect(selectedText($first)).toBe('Last one.');
  });

  test('quotes the post text when the rest of the selection only takes in hidden text and white space', () => {
    const { $first } = posts();
    document.querySelector('#first .Post-actions')!.insertAdjacentHTML('beforebegin', '\n  <span style="visibility: hidden">Hidden</span>\n');

    select((range) => {
      range.setStart($first.find('p')[1].firstChild!, 0);
      range.setEnd(document.querySelector('#second .Post-container')!, 0);
    });

    expect(selectedText($first)).toBe('Last one.');
  });

  test('quotes nothing when the rest of the selection takes in text the reader could select', () => {
    const { $first } = posts();
    document.querySelector('#first .Post-actions')!.insertAdjacentHTML('beforebegin', '<span>Shown</span>');

    select((range) => {
      range.setStart($first.find('p')[1].firstChild!, 0);
      range.setEnd(document.querySelector('#second .Post-container')!, 0);
    });

    expect(selectedText($first)).toBe('');
  });

  test('quotes the post text of a selection that starts just before it, with no text in between', () => {
    const { $first } = posts();
    document.querySelector('#first .Post-header')!.innerHTML = '<button class="Button">Menu</button>';

    select((range) => {
      range.setStart(document.querySelector('#first .Post-header')!, 0);
      range.setEnd($first.find('p')[0].firstChild!, 3);
    });

    expect(selectedText($first)).toBe('One');
  });

  test('quotes nothing from either post when a selection runs from one into the text of the other', () => {
    const { $first, $second } = posts();

    select((range) => {
      range.setStart($first.find('p')[1].firstChild!, 0);
      range.setEnd($second.find('p')[0].firstChild!, 3);
    });

    expect(selectedText($first)).toBe('');
    expect(selectedText($second)).toBe('');
  });

  test("quotes nothing when a selection runs from the post text into the next post's author", () => {
    const { $first } = posts();

    select((range) => {
      range.setStart($first.find('p')[1].firstChild!, 0);
      range.setEnd(document.querySelector('#second .username')!.firstChild!, 2);
    });

    expect(selectedText($first)).toBe('');
  });

  test("quotes nothing when a selection starts in the post's author", () => {
    const { $first } = posts();

    select((range) => {
      range.setStart(document.querySelector('#first .username')!.firstChild!, 0);
      range.setEnd($first.find('p')[0].firstChild!, 3);
    });

    expect(selectedText($first)).toBe('');
  });

  test('quotes nothing when neither end of the selection is in the post text', () => {
    const { $first } = posts();

    select((range) => {
      range.setStart(document.querySelector('#first .Post-header')!, 0);
      range.setEnd(document.querySelector('#second .Post-container')!, 0);
    });

    expect(selectedText($first)).toBe('');
  });

  test('quotes nothing when the selection only touches the end of the post text', () => {
    const { $first } = posts();
    const body = $first[0];

    select((range) => {
      range.setStart(body, body.childNodes.length);
      range.setEnd(document.querySelector('#second .Post-container')!, 0);
    });

    expect(selectedText($first)).toBe('');
  });

  test('leaves the selection itself as it is', () => {
    const { $first } = posts();
    const next = document.querySelector('#second .Post-container')!;

    select((range) => {
      range.setStart($first.find('p')[1].firstChild!, 0);
      range.setEnd(next, 0);
    });
    selectedText($first);

    expect(window.getSelection()!.getRangeAt(0).endContainer).toBe(next);
  });
});

// What the server renders for a code block: BBCode's CODE tag adds the
// highlighter's loader to the block. Keep in step with it.
const script = '<script async src="https://cdn.example/loader.min.js"></script><script>window.hljsLoader.highlightBlocks();</script>';
const pre = (code: string, language = '') => `<pre><code${language ? ` class="${language}"` : ''}>${code}</code>${script}</pre>`;

describe('selectedText keeps code as code', () => {
  // The forum page lists the extensions whose JavaScript it loaded.
  const withMarkdown = (enabled: boolean) => {
    const flarum = (window as any).flarum;
    flarum.extensions = { ...flarum.extensions };

    if (enabled) flarum.extensions['flarum-markdown'] = {};
    else delete flarum.extensions['flarum-markdown'];
  };

  beforeEach(() => withMarkdown(true));
  afterAll(() => withMarkdown(false));

  test('a code block keeps its fence and language, without the highlighter script', () => {
    expect(quote(`<p>Before</p>\n\n${pre('echo "code";', 'language-php')}\n\n<p>After</p>`)).toBe('Before\n\n```php\necho "code";\n```\n\nAfter');
  });

  test('a code block keeps only the language it was written with, not one highlight.js guessed', () => {
    expect(quote(pre('echo 1;', 'language-php hljs'))).toBe('```php\necho 1;\n```');
    expect(quote(pre('no language', 'hljs language-perl'))).toBe('```\nno language\n```');
  });

  test('a code block that holds a fence gets a longer one', () => {
    expect(quote(pre('```\nnested\n```'))).toBe('````\n```\nnested\n```\n````');
  });

  test('a code block with no blank line around it still starts and ends a block', () => {
    expect(quote(`before${pre('x')}after`)).toBe('before\n\n```\nx\n```\n\nafter');
  });

  test('inline code keeps its backticks, even around a backtick', () => {
    expect(quote('<p>Use <code>npm ci</code>, <code>a`b</code> and <code>`x</code></p>')).toBe('Use `npm ci`, ``a`b`` and `` `x ``');
  });

  test('a selection of a whole code block, or of part of one, is quoted as a code block', () => {
    const $body = postBody(`<p>Run:</p>\n\n${pre('let a = 1;\nlet b = 2;', 'language-js')}`);

    select((range) => range.selectNodeContents($body.find('pre')[0]));
    expect(selectedText($body)).toBe('```js\nlet a = 1;\nlet b = 2;\n```');

    select((range) => {
      const text = $body.find('pre code')[0].firstChild!;
      range.setStart(text, 4);
      range.setEnd(text, 9);
    });
    expect(selectedText($body)).toBe('```js\na = 1\n```');
  });

  test('a selection inside inline code is quoted as inline code', () => {
    const $body = postBody('<p>Use <code>npm ci</code> here</p>');

    select((range) => range.selectNodeContents($body.find('code')[0]));
    expect(selectedText($body)).toBe('`npm ci`');
  });

  test('code in an inline spoiler is not escaped, since backslashes are literal in code', () => {
    expect(quote('<p>See <span class="spoiler"><code>x &lt; y</code> and a&lt;b</span> now</p>')).toBe('See >!`x < y` and a\\<b!< now');
  });

  test('code holding ">" in an inline spoiler stays text, or Litedown would read the spoiler as a block', () => {
    expect(quote('<p>See <span class="spoiler"><code>a &gt; b</code></span> public</p>')).toBe('See >!a \\> b!< public');

    const $body = postBody('<p>See <span class="spoiler"><code>a &gt; b</code></span> public</p>');
    select((range) => range.selectNodeContents($body.find('code')[0]));
    expect(selectedText($body)).toBe('>!a \\> b!<');
  });

  test('a code block in a block spoiler stays a code block, unescaped', () => {
    expect(quote(`<details class="spoiler"><p>Hidden:</p>${pre('if (a &lt; b) {}', 'language-js')}</details>`)).toBe(
      '>! Hidden:\n>! \n>! ```js\n>! if (a < b) {}\n>! ```\n'
    );

    const $body = postBody(`<details class="spoiler"><p>Hidden:</p>${pre('if (a &lt; b) {}', 'language-js')}</details>`);
    select((range) => range.selectNodeContents($body.find('pre code')[0]));
    expect(selectedText($body)).toBe('>! ```js\n>! if (a < b) {}\n>! ```\n');
  });

  test('without Markdown, code is quoted as text, as BBCode has no fences or inline code', () => {
    withMarkdown(false);

    expect(quote(`<p>Use <code>npm ci</code></p>\n\n${pre('echo "&lt;b&gt;";', 'language-php')}`)).toBe('Use npm ci\n\necho "<b>";');
  });

  test('code a selection only touches at its edge, or empty code, quotes as nothing', () => {
    const $body = postBody(`${pre('one')}\n\n<p>middle</p>\n\n${pre('two')}`);

    select((range) => {
      range.setStart($body.find('p')[0].firstChild!, 0);
      range.setEnd($body.find('pre code')[1].firstChild!, 0);
    });
    // The blank line after the paragraph is trimmed when the quote is inserted.
    expect(selectedText($body)).toBe('middle\n\n');

    expect(quote('<p>Spaces <code></code> and <code>a</code></p>')).toBe('Spaces  and `a`');
  });

  test('a code span over two lines stays on one in an inline spoiler, which must close on its line', () => {
    expect(quote('<p>Before <span class="spoiler"><code>a<br>\nb</code></span> public</p>')).toBe('Before >!`a b`!< public');
  });

  test('a code span over two lines keeps its line break elsewhere', () => {
    expect(quote('<p>See <code>a<br>\nb</code> here</p>')).toBe('See `a\nb` here');
  });

  test('code holding "!<" in a block spoiler stays escaped text, or Litedown would read it as a spoiler', () => {
    expect(quote(`<details class="spoiler"><p>Text</p>\n\n${pre('a !&lt; b')}</details>`)).toBe('>! Text\n>! \n>! a !\\< b\n');
  });

  test('a code block between images still starts and ends a block', () => {
    const img = (name: string) => `<p><img src="https://example.com/${name}.png" alt=""></p>`;

    expect(quote(`${img('a')}${pre('x')}${img('b')}`)).toBe('![](https://example.com/a.png)\n\n```\nx\n```\n\n![](https://example.com/b.png)');
  });

  test('a backslash just before a code span does not escape its backtick', () => {
    expect(quote('<p>Folder \\<code>file</code> here</p>')).toBe('Folder \\\\`file` here');
  });

  test('a backslash at the end of formatting before a code span does not escape its backtick', () => {
    expect(quote('<p><em>C:\\</em><code>x</code></p>')).toBe('C:\\\\`x`');
  });

  test('code spans either side of formatting stay apart', () => {
    expect(quote('<p><code>a</code><strong><code>b</code></strong></p>')).toBe('`a` `b`');
  });

  test('blank space alone selected in a code block quotes nothing', () => {
    const $body = postBody(pre('a\n\nb'));
    const text = $body.find('pre code')[0].firstChild!;

    select((range) => {
      range.setStart(text, 2);
      range.setEnd(text, 3);
    });

    expect(selectedText($body)).toBe('');
  });
});
