import type { Found, Verdict } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
export interface Category {
    /** The empty id searches all extensions. Other ids match registered server categories. */
    id: string;
    label: Mithril.Children;
    hint?: Mithril.Children;
    empty?: Mithril.Children;
}
export interface DiscoverTabAttrs extends ComponentAttrs {
    starting: boolean;
    oninstall: (packageName: string) => void;
}
/**
 * Finding something to install, with whether each result works with this
 * forum's Flarum said before anything is pressed.
 *
 * The verdicts come in a second request, so results don't wait for them.
 */
export default class DiscoverTab extends Component<DiscoverTabAttrs> {
    /** One formatter for every card's download count; the locale does not change while the page is open. */
    protected compact: Intl.NumberFormat | null;
    oninit(vnode: Mithril.Vnode<DiscoverTabAttrs, this>): void;
    protected query: string;
    protected category: string;
    protected searching: boolean;
    protected searched: boolean;
    protected page: number;
    protected more: boolean;
    protected loadingMore: boolean;
    protected results: Found[];
    protected verdicts: Record<string, Verdict>;
    protected minimumStability: string;
    protected installedNames: string[];
    protected checking: boolean;
    protected error: string | null;
    /** Why "Show more" brought nothing, shown next to it. */
    protected moreError: string | null;
    protected core: string | null;
    protected seq: number;
    /** The query whose results are on screen, so a keystroke can tell if anything changed. */
    protected lastSearched: string | null;
    /**
     * The query, category and source the results on screen belong to, which "Show more"
     * pages through. Not the search box: what is typed there may not have been
     * searched yet, and its second page appended under the first page of
     * something else.
     */
    protected shown: {
        query: string;
        category: string;
        source: string;
    };
    /** The pending debounce, so a new keystroke replaces it rather than adding to it. */
    protected typing: ReturnType<typeof setTimeout> | null;
    view(): JSX.Element;
    items(): ItemList<Mithril.Children>;
    searchForm(): JSX.Element;
    searchControlItems(): ItemList<Mithril.Children>;
    submitted(e: Event): void;
    categoryItems(): ItemList<Category>;
    categories(): JSX.Element;
    selectedCategory(): Category | undefined;
    hint(): JSX.Element;
    empty(): JSX.Element;
    moreButton(): JSX.Element;
    typed(value: string): void;
    pickCategory(id: string): void;
    /**
     * A keystroke, considered.
     *
     * The rule lives in searchPolicy so it can be tested; this is only the timer.
     */
    queueSearch(): void;
    stopTyping(): void;
    onremove(): void;
    card(r: Found): JSX.Element;
    cardItems(r: Found, v?: Verdict): ItemList<Mithril.Children>;
    cardTop(r: Found): JSX.Element;
    protected externalLink(href: string, label: Mithril.Children, className?: string, title?: string): JSX.Element;
    cardMetaItems(r: Found, v?: Verdict): ItemList<Mithril.Children>;
    experiencedMark(): Mithril.Children;
    cardFoot(r: Found, v?: Verdict): JSX.Element;
    cardTagItems(r: Found, v?: Verdict): ItemList<Mithril.Children>;
    replacedTag(r: Found, v?: Verdict): Mithril.Children;
    protected warningTag(label: Mithril.Children, why: string): JSX.Element;
    /**
     * Four states, and "we don't know yet" is one of them. Collapsing unknown
     * into "no" hides working extensions; collapsing it into "yes" offers ones
     * that cannot install. Either way somebody stops believing the badge.
     */
    badge(v?: Verdict): JSX.Element;
    abandonedTitle(r: Found): string;
    /**
     * The search result's replacement stands in only until the verdict arrives:
     * the verdict has followed the chain, and null there means nothing usable.
     */
    replacement(r: Found, v?: Verdict): string | null;
    cardActionItems(r: Found, v?: Verdict): ItemList<Mithril.Children>;
    installedTag(label: Mithril.Children): JSX.Element;
    installButton(name: string, label: Mithril.Children): JSX.Element;
    /** Whether a package is known to work here, under this name. */
    installable(v?: Verdict): boolean;
    /** Whether the forum's minimum stability lets Composer install this release. */
    allowed(v: Verdict): boolean;
    /** A download count, abbreviated the way the forum's locale does it: 220K, 1.5M; 220 k, 1,5 M in French. */
    short(n: number): string;
    search(): void;
    /** The next page, appended to what is already on screen. */
    showMore(): void;
    checkCompat(names: string[], mine: number): void;
}
