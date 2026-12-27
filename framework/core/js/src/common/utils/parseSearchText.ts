import escapeRegExp from './escapeRegExp';

export interface SearchText {
  /** The text outside quotes, or all of it when nothing is quoted. */
  words: string;
  /** What is in quotes, to be found exactly as written. */
  phrases: string[];
}

/**
 * Straight, curly („low-high“ too) and angle quotes. Quotes after a colon hold
 * a gambit's value, one after a digit is a measurement (12") and a straight one
 * after a letter is part of the word, as in the Hebrew צה"ל: the first three
 * alternatives step over those.
 *
 * The backend's `Flarum\Search\SearchText` follows the same rules.
 */
const PHRASE = /:["“”„‟][^"“”„‟]*["“”„‟]|[\p{N}:]["“”„‟«]|[\p{L}\p{M}]"|["“”„‟]([^"“”„‟]*)["“”„‟]|«([^«»]*)»/gu;

function replacePhrases(query: string, replacer: (quoted: string, phrase: string) => string): string {
  return query.replace(PHRASE, (match: string, inQuotes?: string, inGuillemets?: string) => {
    const phrase = collapseSpaces(inQuotes ?? inGuillemets ?? '');

    return phrase ? replacer(match, phrase) : match;
  });
}

/**
 * Swap each quoted phrase in a query for a placeholder without spaces, so the
 * rest can be worked on. The second value puts them back into a string.
 */
export function protectPhrases(query: string): [string, (text: string) => string] {
  const phrases: string[] = [];

  return [
    replacePhrases(query, (quoted) => `\0${phrases.push(quoted) - 1}\0`),
    (text) => text.replace(/\0(\d+)\0/g, (placeholder, index) => phrases[index] ?? placeholder),
  ];
}

// No default export: only that would reach extensions, without the others.
export function parseSearchText(query: string): SearchText {
  const phrases: string[] = [];

  const words = replacePhrases(query, (_quoted, phrase) => {
    if (!phrases.includes(phrase)) phrases.push(phrase);

    return ' ';
  });

  return { words: phrases.length ? collapseSpaces(words) : query, phrases };
}

/**
 * An expression matching what a search query finds, for highlighting it:
 * quoted phrases as a whole, and the other words together or each on its own.
 */
export function searchHighlightRegExp(query: string): RegExp {
  const { words, phrases } = parseSearchText(query);

  // Punctuation left between phrases isn't searched for.
  const isWord = (text: string) => !!text && (!phrases.length || /[\p{L}\p{N}]/u.test(text));

  const alternatives = [...phrases.sort((a, b) => b.length - a.length), ...[words.trim(), ...words.trim().split(/\s+/)].filter(isWord)].map(
    escapeRegExp
  );

  return new RegExp(alternatives.join('|'), 'gi');
}

function collapseSpaces(text: string): string {
  return text.replace(/\s+/g, ' ').trim();
}
