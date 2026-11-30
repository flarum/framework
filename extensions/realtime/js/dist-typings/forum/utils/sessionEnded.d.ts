/**
 * The forum refused this page's own user channel, so its session has ended while
 * the page still shows the user signed in, and no more updates will arrive.
 */
export declare function userChannelRefused(error?: {
    status?: number;
}): void;
/**
 * The forum gave the ended session a new CSRF token, which the login form needs
 * and which only a successful request through `app.request` picks up. Fetched on
 * the click: earlier requests from the ended session can each replace it.
 */
export declare function logInAgain(): Promise<unknown>;
