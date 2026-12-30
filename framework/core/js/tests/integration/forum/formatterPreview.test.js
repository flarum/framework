import { execFileSync } from 'child_process';
import fs from 'fs';
import path from 'path';

import * as mentions from '../../../../../../extensions/mentions/js/src/forum/utils/textFormatter';

const tags = { general: ['1', 'General'], हिन्दी: ['2', 'Hindi'] };

function filterTagMentions(tag) {
  const [id, name] = tags[tag.getAttribute('slug')] ?? [];

  if (!id) return tag.invalidate();

  tag.setAttribute('id', id);
  tag.setAttribute('tagname', name);
}

function postFilterTagMentions(tag) {
  tag.setAttribute('deleted', false);
  tag.setAttribute('color', '#888');
  tag.setAttribute('icon', 'fas fa-comment');
}

const texts = {
  paragraphs: 'one\ntwo\n\nthree  \nfour',
  'inline markdown': '**bold** _italic_ ~~gone~~ `<code>` ^sup^ ~sub~ \\*escaped\\*',
  headings: '# One\n\n### Three',
  lists: '- a\n- b\n  1. c\n  2. d\n\n3. three\n4. four',
  'task lists': '- [ ] todo\n- [x] done',
  quotes: '> outer\n> > inner **bold**',
  'code blocks': '```php\n<?php echo "<b>&";\n```\n\n    indented',
  'links and images': '[text](http://example.org "ti\\"t<le") ![alt](http://example.org/a.png "title")\n\nhttp://example.org/?a=1&b=2',
  'links to the forum': '[here](http://localhost/d/1) and http://localhost/d/1-slug/2',
  spoilers: '>! block\n>! spoiler\n\n>!inline!<',
  'inline bbcodes': '[b]b[/b] [i]i[/i] [u]u[/u] [s]s[/s] [color=red]red[/color] [size=20]big[/size] [center]middle[/center]',
  'bbcode quotes': '[quote]plain[/quote]\n[quote=Some "one"]with an author[/quote]',
  'bbcode code blocks': '[code]<b>&amp;</b>[/code]\n[code=js]let a = "</script>";[/code]',
  'bbcode lists': '[list]\n[*]a\n[*]b\n[/list]\n[list=1]\n[*]c [list][*]nested[/list]\n[/list]',
  'bbcode links and images':
    '[url=http://example.org]x[/url] [url]http://example.org[/url] [email]a@example.org[/email] [img]http://example.org/a.png[/img]',
  'nested tags': '[b]a [i]b **c [u]d[/u]** e[/i] f[/b]',
  'unclosed tags': '[b]a [i]b',
  'html and unsafe values': '<script>alert(1)</script> <b onclick="x">y</b> &amp; & < > " \' [url=javascript:alert(1)]x[/url]',
  emoji: ':) :D >:( 😀 👩‍👩‍👧',
  'tag mentions': '#general and #general (#general) **#general**\n#general, `#general` "#general" “#general” é#general 日本語#हिन्दी\n\n- #general-\n- #हिन्दी now {#general}',
  unicode: 'é 日本語 العربية 𝒳',
};

// Needs PHP and Composer's packages, which not everyone working on the JavaScript has. CI does.
const canBuild = process.env.CI || fs.existsSync(path.resolve(process.cwd(), '../../../vendor/autoload.php'));

// The browser's preview against the server's renderer, both built from the bundled extensions' templates.
(canBuild ? describe : describe.skip)('the composer preview', () => {
  let server;

  beforeAll(() => {
    const script = path.resolve(process.cwd(), '../tests/fixtures/preview/build.php');
    const built = JSON.parse(execFileSync('php', [script], { input: JSON.stringify(texts), maxBuffer: 32 * 1024 * 1024 }).toString());

    expect(built.unsupported).toEqual([]);
    expect(window.XSLTProcessor).toBeUndefined();

    // What the script calls in the forum's and flarum/mentions' JavaScript.
    window.app = { translator: { trans: (id) => (id === 'flarum-bbcode.forum.quote.wrote' ? 'schrieb' : id) } };
    window.flarum.extensions = { 'flarum-mentions': { ...mentions, filterTagMentions, postFilterTagMentions } };

    window.eval(built.js);
    server = built.server;
  }, 60000);

  function previewed(...texts) {
    const element = document.createElement('div');

    texts.forEach((text) => window.s9e.TextFormatter.preview(text, element));

    // Instructions to the preview, which only it has.
    element.querySelectorAll('*').forEach((child) => {
      child
        .getAttributeNames()
        .filter((name) => name.startsWith('data-s9e-livepreview-'))
        .forEach((name) => child.removeAttribute(name));
    });

    return element.innerHTML;
  }

  function rendered(name) {
    const element = document.createElement('div');
    element.innerHTML = server[name];
    return element.innerHTML;
  }

  it.each(Object.keys(texts))('shows %s as the server renders them', (name) => {
    expect(previewed(texts[name])).toBe(rendered(name));
  });

  it('updates as the text is typed', () => {
    const text = texts['nested tags'];
    const typed = [...text].map((_, i) => text.slice(0, i + 1));

    expect(previewed(...typed)).toBe(rendered('nested tags'));
  });
});
