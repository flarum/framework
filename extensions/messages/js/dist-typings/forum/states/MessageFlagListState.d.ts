import PaginatedListState from 'flarum/common/states/PaginatedListState';
import type DialogMessageFlag from '../models/DialogMessageFlag';
/** Reported private messages, one per message, newest first: alongside flarum/flags' flagged posts. */
export default class MessageFlagListState extends PaginatedListState<DialogMessageFlag> {
    constructor();
    /** How many lists show this state now: the dropdown while open, or the page. */
    shown: number;
    get type(): string;
    load(): Promise<void>;
    /** Reports have come or gone: start again from the first page, at once if the list is on screen. */
    invalidate(): void;
}
