import fs from 'fs';
import path from 'path';

// The code RendererGenerator generates around the runtime, with a renderNode written for the test.
const runtime = fs.readFileSync(path.resolve(process.cwd(), '../src/Formatter/Preview/runtime.js'), 'utf8');

function createRenderer(renderNode, params = {}) {
  return new Function('params', `let out = ''; ${runtime} function renderNode(node, position, last) { ${renderNode} } return { render };`)(params);
}

function render(xml, renderNode, params) {
  const fragment = createRenderer(renderNode, params).render(new DOMParser().parseFromString(xml, 'text/xml'), document);
  const div = document.createElement('div');
  div.append(fragment);
  return div;
}

const content = "if (node.nodeType === 3) { out += escapeText(node.textContent); return; } if (node.nodeName !== 'X') { return apply(node); }";

describe('the preview runtime', () => {
  it('renders nested nodes and escapes text', () => {
    const div = render('<r>a <X>b &lt;i&gt; <X>c</X></X></r>', content + "out += '<b>'; apply(node); out += '</b>';");

    expect(div.innerHTML).toBe('a <b>b &lt;i&gt; <b>c</b></b>');
  });

  it('starts from scratch each time', () => {
    const renderer = createRenderer(content + "out += '<b>'; apply(node); out += '</b>';");
    const xml = new DOMParser().parseFromString('<r><X>a</X></r>', 'text/xml');

    expect(renderer.render(xml, document).textContent).toBe('a');
    expect(renderer.render(xml, document).textContent).toBe('a');
  });

  it('keeps the last declaration of an attribute', () => {
    const div = render('<r><X/></r>', content + `out += '<a class="x" title="a=b c"' + ' CLASS="y"'; mergeAttributes(); out += '>z</a>';`);

    expect(div.firstChild.getAttribute('class')).toBe('y');
    expect(div.firstChild.getAttribute('title')).toBe('a=b c');
  });

  it('only puts the text of rendered nodes in an attribute', () => {
    const div = render(
      '<r><X>a &quot;<X>b</X></X></r>',
      content + `out += '<i title="' + escapeAttribute(renderText(() => apply(node))) + '"></i>';`
    );

    expect(div.firstChild.getAttribute('title')).toBe('a "');
    expect(div.childNodes).toHaveLength(1);
  });

  it('evaluates XPath, with strings and the current node inlined', () => {
    const xml = `<r><X id="1" ref="it's"/><X id="it's"/><X id="2"/></r>`;

    const values = render(
      xml,
      content +
        `out += '[' + evaluateString('count(../X[@id=' + exportAttribute(node, 'ref') + '])', node)
           + evaluateString('count(' + getNodePath(node) + '/following-sibling::X)', node)
           + evaluateBoolean('@ref=' + exportString(params.p), node)
           + evaluateNodes('../X', node).length + ']';`,
      { p: "it's" }
    );

    expect(values.textContent).toBe('[12true3][01false3][00false3]');
  });

  it('recreates scripts as they were', () => {
    const div = render('<r><X/></r>', content + 'out += \'<script data-a="1">run()</script>\';');

    expect(div.querySelector('script').dataset.a).toBe('1');
    expect(div.querySelector('script').textContent).toBe('run()');
  });

  it('does not let a value close the script or style it is in', () => {
    const div = render(
      '<r><X a="&lt;/script&gt;&lt;i&gt;" b="&lt;/style&gt;&lt;i&gt;"/></r>',
      content + "out += '<script>' + escapeScript(getAttribute(node, 'a')) + '</script><style>' + escapeStyle(getAttribute(node, 'b')) + '</style>';"
    );

    expect(div.children).toHaveLength(2);
  });
});
