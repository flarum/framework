import type IGambit from './query/IGambit';
import { protectPhrases } from './utils/parseSearchText';
import AuthorGambit from './query/discussions/AuthorGambit';
import CreatedGambit from './query/discussions/CreatedGambit';
import HiddenGambit from './query/discussions/HiddenGambit';
import UnreadGambit from './query/discussions/UnreadGambit';
import EmailGambit from './query/users/EmailGambit';
import GroupGambit from './query/users/GroupGambit';
import BouncedGambit from './query/users/BouncedGambit';
import DiscussionGambit from './query/discussions/DiscussionGambit';
import SourceGambit from './query/posts/SourceGambit';

/**
 * The gambit registry. A map of resource types to gambit classes that
 * should be used to filter resources of that type. Gambits are automatically
 * converted to API filters when requesting resources. Gambits must be applied
 * on a filter object that has a `q` property containing the search query.
 */
export default class GambitManager {
  gambits: Record<string, Array<new () => IGambit>> = {
    discussions: [AuthorGambit, CreatedGambit, GroupGambit, HiddenGambit, UnreadGambit],
    posts: [AuthorGambit, DiscussionGambit, SourceGambit],
    users: [EmailGambit, GroupGambit, BouncedGambit],
  };

  public apply(type: string, filter: Record<string, any>): Record<string, any> {
    filter.q = this.match(type, filter.q, (gambit, matches, negate) => {
      const additions = gambit.toFilter(matches, negate);

      Object.keys(additions).forEach((key) => {
        if (key in filter && gambit.predicates && Array.isArray(additions[key])) {
          filter[key] = filter[key].concat(additions[key]);
        } else {
          filter[key] = additions[key];
        }
      });
    });

    return filter;
  }

  public match(type: string, query: string, onmatch: (gambit: IGambit, matches: string[], negate: boolean, bit: string) => void): string {
    const gambits = this.for(type).filter((gambit) => gambit.enabled());

    if (gambits.length === 0) return query;

    // What is in quotes is text to search for, so each phrase is one bit.
    const [protectedQuery, restorePhrases] = protectPhrases(query);
    query = protectedQuery;

    const bits: string[] = query.split(' ');

    for (const gambit of gambits) {
      for (const protectedBit of bits) {
        const bit = restorePhrases(protectedBit);
        const pattern = new RegExp(`^(-?)${gambit.pattern()}$`, 'i');
        let matches = bit.match(pattern);

        // If the translated pattern didn't match, try the canonical English
        // pattern as an alias — so English always works regardless of locale.
        const canonicalPattern = gambit.canonicalPattern?.();

        if (!matches && canonicalPattern && canonicalPattern !== gambit.pattern()) {
          matches = bit.match(new RegExp(`^(-?)${canonicalPattern}$`, 'i'));
        }

        if (matches) {
          const negate = matches[1] === '-';

          matches.splice(1, 1);

          onmatch(gambit, matches, negate, bit);

          query = query.replace(protectedBit, '');
        }
      }
    }

    query = query.trim().replace(/\s+/g, ' ');

    return restorePhrases(query);
  }

  public from(type: string, q: string, filter: Record<string, any>): string {
    const gambits = this.for(type);

    if (gambits.length === 0) return q;

    Object.keys(filter).forEach((filterKey) => {
      const negate = filterKey[0] === '-';
      const key = negate ? filterKey.substring(1) : filterKey;

      for (const gambit of gambits) {
        if (gambit.filterKey() !== key) continue;

        q += ` ${gambit.fromFilter(filter[filterKey], negate)}`;
      }
    });

    return q;
  }

  for(type: string): Array<IGambit> {
    return (this.gambits[type] || []).map((gambitClass) => new gambitClass());
  }
}
