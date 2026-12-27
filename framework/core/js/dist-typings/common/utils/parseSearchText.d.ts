export interface SearchText {
    /** The text outside quotes, or all of it when nothing is quoted. */
    words: string;
    /** What is in quotes, to be found exactly as written. */
    phrases: string[];
}
/**
 * Swap each quoted phrase in a query for a placeholder without spaces, so the
 * rest can be worked on. The second value puts them back into a string.
 */
export declare function protectPhrases(query: string): [string, (text: string) => string];
export declare function parseSearchText(query: string): SearchText;
/**
 * An expression matching what a search query finds, for highlighting it:
 * quoted phrases as a whole, and the other words together or each on its own.
 */
export declare function searchHighlightRegExp(query: string): RegExp;
