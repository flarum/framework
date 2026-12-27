import PaginatedListState, { PaginatedListParams } from 'flarum/common/states/PaginatedListState';
import DialogMessage from '../../common/models/DialogMessage';
export interface MessageStreamParams extends PaginatedListParams {
}
/**
 * The messages of one conversation, newest first, as pages of offsets from
 * the newest end. Opened from a permalink, the pages hold a block part-way
 * through and grow in both directions; otherwise they start at the newest end
 * and grow back.
 */
export default class MessageStreamState<P extends MessageStreamParams = MessageStreamParams> extends PaginatedListState<DialogMessage, P> {
    constructor(params: P, page?: number);
    get type(): string;
    getAllItems(): DialogMessage[];
    /** Whether the newest messages are held, rather than a block further back. */
    atNewestEnd(): boolean;
    holds(id: string): boolean;
    /**
     * Takes in a message just sent to the conversation.
     *
     * Every page held is now one further from the newest end, so the offsets
     * the next load is worked out from move with it. The message itself joins
     * the newest page when that is held; otherwise it arrives with the newer
     * messages when they are loaded, in order. The base push() appended a page
     * of its own, which the next load of older messages then skipped over.
     */
    push(message: DialogMessage): void;
    /**
     * Lets go of a message that was deleted for good, push() in reverse: every
     * page further from the newest end than the one it was on is now one nearer,
     * so the next load starts where it should rather than skipping a message.
     * The page keeps its array, and with it what the server said about it.
     */
    remove(message: DialogMessage): void;
    /**
     * Brings in what arrived while events were not being received, after a
     * reconnect: the newest page is fetched and whatever it holds that this
     * doesn't is taken in, oldest first. When none of it is held already, more
     * than a page arrived meanwhile, and the conversation starts over from its
     * newest end. Away from the newest end nothing is missing from what is
     * held, so there is nothing to fetch.
     */
    catchUp(): Promise<void>;
    /**
     * Starts over from the newest messages. A refresh() of a conversation opened
     * from a permalink returns to the permalinked message instead.
     */
    loadNewest(): Promise<void>;
    /** As many messages as the forum gives in one answer. */
    static REFRESH_BATCH: number;
    /**
     * Fetches the messages held again, after a reconnect, for what changed on
     * them while events were not being received: likes, edits, deletions. One
     * that doesn't come back was deleted for good, and is let go of. They are asked
     * for by id, so each one held is fetched however the pages around it moved:
     * messages that arrived live, or meanwhile, or were deleted. The store takes
     * in what comes back, and the pages stay as they are. Messages that arrived
     * meanwhile are catchUp()'s to bring in.
     */
    refreshHeld(): Promise<void>;
}
