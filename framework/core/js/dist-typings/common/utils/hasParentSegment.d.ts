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
export default function hasParentSegment(url: string): boolean;
