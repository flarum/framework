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
    user(): false | User;
    processedBy(): false | User;
}
