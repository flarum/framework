export interface ComposeLink {
    usernames: string[];
    groupIds: string[];
    content: string;
    /** Recipients that can't be usernames or group IDs: counted, but not repeated back to the member. */
    malformed: number;
}
/**
 * Read with `URLSearchParams`, not Mithril's route params: those leave `+`
 * undecoded, turn "true" and "false" into booleans, and keep only the last of
 * a repeated key.
 */
export declare function parseComposeLink(query: string): ComposeLink;
/** The query of a path as the router hands it over: only its first `?` starts it, and a `?` after that is part of a value. */
export declare function queryOf(path: string): string;
/** Opened by the messages page once it is shown, so leaving the page before doesn't minimize the composer. */
export declare function queueComposeLink(link: ComposeLink): void;
export declare function openQueuedComposeLink(): void;
/** A link only ever fills in the composer, so it can't send anything on the member's behalf. */
export default function openComposeLink(link: ComposeLink): Promise<void>;
