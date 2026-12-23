import { parseSearchText, searchHighlightRegExp } from '../../../../src/common/utils/parseSearchText';

describe('parseSearchText', () => {
  test.each([
    ['red apple', 'red apple', []],
    ['"red apple"', '', ['red apple']],
    ['best "red apple" pie', 'best pie', ['red apple']],
    ['"red apple" "green pear"', '', ['red apple', 'green pear']],
    ['"red apple""green pear"', '', ['red apple', 'green pear']],
    ['"red apple" "red  apple"', '', ['red apple']],
    ['“red apple” pie', 'pie', ['red apple']],
    ['„red apple“ pie', 'pie', ['red apple']],
    ['«\u00a0red apple\u00a0» pie', 'pie', ['red apple']],
    ['"red apple', '"red apple', []],
    ['pie ""', 'pie ""', []],
    ['a 12" and 14" pipe', 'a 12" and 14" pipe', []],
    ['a 12" and "red apple" pipe', 'a 12" and pipe', ['red apple']],
    ['author:"toby" best "red apple"', 'author:"toby" best', ['red apple']],
    ['"" "red apple"', '""', ['red apple']],
    ['צה"ל ארה"ב', 'צה"ל ארה"ב', []],
    ['author:"toby"', 'author:"toby"', []],
  ])('parses %s', (query, words, phrases) => {
    expect(parseSearchText(query)).toEqual({ words, phrases });
  });
});

describe('searchHighlightRegExp', () => {
  const matches = (query: string, text: string) => text.match(searchHighlightRegExp(query));

  test('matches a quoted phrase as a whole, and not its words', () => {
    expect(matches('"red apple"', 'An apple, a red one: a Red Apple')).toEqual(['Red Apple']);
  });

  test('matches the words around a phrase each on their own', () => {
    expect(matches('best "red apple" pie', 'pie of red apple, the best apple')).toEqual(['pie', 'red apple', 'best']);
  });

  test('matches unquoted words together or each on their own', () => {
    expect(matches('red apple', 'red apple, apple')).toEqual(['red apple', 'apple']);
  });

  test('prefers the longer of two phrases that start the same', () => {
    expect(matches('"red apple" "red apple pie"', 'a red apple pie')).toEqual(['red apple pie']);
  });

  test('leaves out punctuation between phrases', () => {
    expect(matches('"red apple", "pie"', 'a red apple, a pie')).toEqual(['red apple', 'pie']);
  });

  test('takes special characters literally', () => {
    expect(matches('"c++ (new)"', 'learn C++ (new) now')).toEqual(['C++ (new)']);
  });
});
