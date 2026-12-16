import Model from 'flarum/common/Model';
import type User from 'flarum/common/models/User';
/** One message in the copy a report holds, as its reporter read it. */
export interface DialogMessageFlagCopy {
    id: number;
    number: number;
    userId: number | null;
    createdAt: string;
    editedAt: string | null;
    contentHtml: string;
    /** The message that was reported; the others are the context the reporter shared. */
    reported: boolean;
}
export default class DialogMessageFlag extends Model {
    reason(): string | null;
    reasonDetail(): string | null;
    createdAt(): Date;
    excerpt(): string;
    /** Only on a single report, not in the list. */
    messages(): DialogMessageFlagCopy[] | undefined;
    user(): false | User | null;
    author(): false | User | null;
    /** Every open report of the same message, this one among them. */
    reports(): false | (DialogMessageFlag | undefined)[];
    snapshotUsers(): false | (User | undefined)[];
}
