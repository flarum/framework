import type { IFormModalAttrs } from './FormModal';
import FormModal from './FormModal';
import type Mithril from 'mithril';
import type SearchState from '../states/SearchState';
import KeyboardNavigatable from '../utils/KeyboardNavigatable';
import Stream from '../utils/Stream';
import ItemList from '../utils/ItemList';
import GambitsAutocomplete from '../utils/GambitsAutocomplete';
import type { GlobalSearchSource } from './AbstractGlobalSearch';
export interface ISearchModalAttrs extends IFormModalAttrs {
    onchange: (value: string) => void;
    searchState: SearchState;
    sources: GlobalSearchSource[];
}
export default class SearchModal<CustomAttrs extends ISearchModalAttrs = ISearchModalAttrs> extends FormModal<CustomAttrs> {
    static LIMIT: number;
    protected searchState: SearchState;
    protected query: Stream<string>;
    /**
     * An array of SearchSources.
     */
    protected sources: GlobalSearchSource[];
    /**
     * The key of the currently-active search source.
     */
    protected activeSource: Stream<GlobalSearchSource>;
    /**
     * The sources that are still loading results.
     */
    protected loadingSources: string[];
    protected loadingQueries: Record<string, Set<string>>;
    /**
     * Kept because a source may count a query as cached from the moment it
     * requests it, so `isCached()` can't tell whether it has results.
     */
    protected failedQueries: Record<string, Set<string>>;
    /**
     * The index of the currently-selected <li> in the results list. This can be
     * a unique string (to account for the fact that an item's position may jump
     * around as new results load), but otherwise it will be numeric (the
     * sequential position within the list).
     */
    protected index: number;
    protected navigator: KeyboardNavigatable;
    protected searchTimeout?: number;
    protected inputScroll: Stream<number>;
    protected gambitsAutocomplete: Record<string, GambitsAutocomplete>;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    title(): Mithril.Children;
    className(): string;
    content(): Mithril.Children;
    tabs(): JSX.Element;
    tabItems(): ItemList<Mithril.Children>;
    activeTabItems(): ItemList<Mithril.Children>;
    switchSource(source: GlobalSearchSource): void;
    gambits(): JSX.Element[];
    /**
     * Transforms a simple search text to wrap valid gambits in a mark tag.
     * @example `lorem ipsum is:unread dolor` => `lorem ipsum <mark>is:unread</mark> dolor`
     */
    gambifyInput(): Mithril.Children;
    onupdate(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    search(query: string): void;
    /**
     * Resolves when the request fails too, as the request has already shown its
     * error by then (see `Application.request()`). Any other error is passed on.
     */
    protected loadResults(source: GlobalSearchSource, query: string): Promise<void>;
    protected isLoading(source: GlobalSearchSource, query: string): boolean;
    /**
     * Whether the active source has yet to load results for what is typed.
     */
    protected isLoadingResults(): boolean;
    protected hasFailed(source: GlobalSearchSource, query: string): boolean;
    /**
     * Navigate to the currently selected search result and close the list.
     */
    selectResult(): void;
    /**
     * Closes the modal once one of its links is followed. Following one to the
     * page that's already open doesn't start a new page, which is otherwise
     * what closes it. Clicks meant for a new tab or window leave it open.
     */
    protected onLinkClick(e: MouseEvent): void;
    /**
     * Clear the search
     */
    clear(): void;
    /**
     * Get all of the search result items that are selectable.
     */
    selectableItems(): JQuery;
    /**
     * Get the position of the currently selected search result item.
     * Returns zero if not found.
     */
    getCurrentNumericIndex(): number;
    /**
     * Get the <li> in the search results with the given index (numeric or named).
     */
    getItem(index: number): JQuery;
    /**
     * Set the currently-selected search result item to the one with the given
     * index.
     */
    setIndex(index: number, scrollToItem?: boolean): void;
    inputElement(): JQuery<HTMLInputElement>;
    defaultActiveSource(): string | null;
    defaultFilters(): Record<string, Record<string, any>>;
    prefill(value: string): string;
}
