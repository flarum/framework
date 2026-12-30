// Functions used by the code RendererGenerator generates, which only includes the ones it needs. They
// share its `out`, `params` and `renderNode`. Each has to start and end at the start of a line.

function apply(node) {
  forEach(node.childNodes, renderNode);
}

function escapeAttribute(value) {
  return escapeText(value).replace(/"/g, '&quot;');
}

// A value can't close the script, on its own or with the value after it. Other "<" may be operators.
function escapeScript(value) {
  return String(value).replace(/<(?=[/!]|$)/g, '\\u003C');
}

function escapeStyle(value) {
  return String(value).replace(/</g, '\\3C ');
}

function escapeText(value) {
  return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function evaluate(expr, node, type) {
  return new XPathEvaluator().evaluate(expr, node, (prefix) => 'urn:s9e:TextFormatter:' + prefix, type, null);
}

function evaluateBoolean(expr, node) {
  return evaluate(expr, node, 3).booleanValue;
}

function evaluateNodes(expr, node) {
  const nodes = [];
  const result = evaluate(expr, node, 7);
  for (let i = 0; i < result.snapshotLength; ++i) {
    nodes.push(result.snapshotItem(i));
  }
  return nodes;
}

// Browsers don't agree on how XPath converts numbers to strings.
function evaluateString(expr, node) {
  const result = evaluate(expr, node, 0);
  return result.resultType === 1 ? String(result.numberValue) : evaluate(expr, node, 2).stringValue;
}

// A missing attribute is an empty node-set, which is not equal to anything.
function exportAttribute(node, name) {
  return node.hasAttribute(name) ? exportString(node.getAttribute(name)) : '/..';
}

// XPath strings have no escape sequences.
function exportString(value) {
  const str = String(value ?? '');
  return str.indexOf("'") < 0 ? "'" + str + "'" : "concat('" + str.replace(/'/g, "',\"'\",'") + "')";
}

function forEach(nodes, callback) {
  for (let i = 0; i < nodes.length; ++i) {
    callback(nodes[i], i + 1, nodes.length);
  }
}

function getAttribute(node, name) {
  return node.getAttribute(name) || '';
}

function getNodePath(node) {
  let path = '';
  for (; node.parentNode; node = node.parentNode) {
    let position = 1;
    for (let sibling = node.previousElementSibling; sibling; sibling = sibling.previousElementSibling) {
      ++position;
    }
    path = '/*[' + position + ']' + path;
  }
  return path;
}

function isDifferent(a, b) {
  if (a === null || b === null) {
    return false;
  }
  return typeof a === 'number' || typeof b === 'number' ? toNumber(a) !== toNumber(b) : a !== b;
}

function isEqual(a, b) {
  return a !== null && a === b;
}

// When an attribute is declared twice XSLT keeps the last one, but HTML keeps the first.
function mergeAttributes() {
  const position = out.lastIndexOf('<');
  const attributes = {};
  out =
    out.slice(0, position) +
    out.slice(position).replace(/ ([^\s=]+)(?:="[^"]*")?/g, (attribute, name) => {
      attributes[' ' + name.toLowerCase()] = attribute;
      return '';
    });
  for (const name in attributes) {
    out += attributes[name];
  }
}

function normalizeSpace(value) {
  return value.replace(/[ \t\n\r]+/g, ' ').replace(/^ | $/g, '');
}

// The content of a template element is inert: nothing in it loads or runs.
function parseHTML(html) {
  const template = document.createElement('template');
  template.innerHTML = html;
  return template.content;
}

function render(xml, targetDoc) {
  out = '';
  apply(xml);
  const fragment = targetDoc.importNode(parseHTML(out), true);

  // Scripts made by the HTML parser never run, those made by XSLT do.
  fragment.querySelectorAll('script').forEach((parsed) => {
    const script = targetDoc.createElement('script');
    for (const attribute of parsed.attributes) {
      script.setAttribute(attribute.name, attribute.value);
    }
    script.textContent = parsed.textContent;
    parsed.replaceWith(script);
  });

  return fragment;
}

function renderHTML(callback) {
  const before = out;
  out = '';
  callback();
  const html = out;
  out = before;
  return html;
}

function renderText(callback) {
  return parseHTML(renderHTML(callback)).textContent;
}

function substring(value, position, length) {
  const start = Math.round(position);
  const end = length === undefined ? Infinity : start + Math.round(length);
  return Array.from(value)
    .filter((c, i) => i + 1 >= start && i + 1 < end)
    .join('');
}

function substringAfter(value, needle) {
  const position = value.indexOf(needle);
  return position < 0 ? '' : value.slice(position + needle.length);
}

function substringBefore(value, needle) {
  return value.slice(0, Math.max(0, value.indexOf(needle)));
}

// XPath's own rules: no exponents, no hexadecimal, and an empty string is not zero.
function toNumber(value) {
  return typeof value === 'number' ? value : /^[ \t\n\r]*-?(?:\d+\.?\d*|\.\d+)[ \t\n\r]*$/.test(String(value)) ? Number(value) : NaN;
}

function translate(value, from, to) {
  const search = Array.from(from);
  const replace = Array.from(to);
  return Array.from(value)
    .map((c) => (search.indexOf(c) < 0 ? c : replace[search.indexOf(c)] || ''))
    .join('');
}
