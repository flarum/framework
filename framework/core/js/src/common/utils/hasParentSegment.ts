/**
 * Whether the path of a URL has a `..` segment, plain or percent-encoded.
 *
 * Browsers resolve the plain form before sending a request, and some web
 * servers (nginx) decode and resolve the encoded one, so either can end up at
 * another path than the one the URL was built for. A proxy in front of the
 * server may decode it once more, so every level of encoding counts.
 *
 * A segment that stays within its own encoded value (`a%2F..%2Fb`) counts too:
 * servers disagree on separators and decoding, so what is balanced for one can
 * climb on another.
 */
export default function hasParentSegment(url: string): boolean {
  const path = url
    // Browsers drop these from a URL, which can join two dots or bare them.
    .replace(/[\t\n\r]|^[\x00-\x20]+|[\x00-\x20]+$/g, '')
    .split(/[?#]/, 1)[0];

  let decoded = path;
  let encoded;

  do {
    encoded = decoded;
    decoded = encoded.replace(/%(?:25)*([0-9a-f]{2})/gi, (_, hex) => String.fromCharCode(parseInt(hex, 16)));
  } while (decoded !== encoded);

  return decoded.split(/[/\\?#]/).includes('..');
}
