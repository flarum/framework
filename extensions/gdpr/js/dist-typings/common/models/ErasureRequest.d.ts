import Model from 'flarum/common/Model';
import User from 'flarum/common/models/User';
export default class ErasureRequest extends Model {
    status(): string;
    reason(): string;
    createdAt(): Date | null | undefined;
    userConfirmedAt(): Date | null | undefined;
    processedAt(): Date | null | undefined;
    autoAttempts(): number;
    processorComment(): string;
    processedMode(): string;
    /** Whether a moderator chose `processedMode`. */
    modeChosen(): boolean;
    /** Whether the request still awaits the user's confirmation or processing. */
    isOpen(): boolean;
    /** The status as the user who made the request sees it: a manual request is processing until a moderator completes it. */
    statusForUser(): string;
    user(): false | User;
    processedBy(): false | User;
}
