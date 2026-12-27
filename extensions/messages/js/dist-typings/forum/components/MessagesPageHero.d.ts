import Hero, { IHeroAttrs } from 'flarum/forum/components/Hero';
import ItemList from 'flarum/common/utils/ItemList';
import type Dialog from '../../common/models/Dialog';
import type Mithril from 'mithril';
export interface IMessagesPageHeroAttrs extends IHeroAttrs {
    /** The open conversation, which the hero then heads in place of the page. */
    dialog?: Dialog | null;
    /** The conversation the address names is still loading: its band is kept for it, empty. */
    loading?: boolean;
    /** After its members or title changed, for the notice of it to be brought into the stream. */
    onchange?: () => void;
    onleave?: () => void;
}
export default class MessagesPageHero<CustomAttrs extends IMessagesPageHeroAttrs = IMessagesPageHeroAttrs> extends Hero<CustomAttrs> {
    /** How many of a group's groups and members are shown before counting the rest. */
    static AVATARS: number;
    className(): string;
    bodyItems(): ItemList<Mithril.Children>;
    contentItems(): ItemList<Mithril.Children>;
    /**
     * The other member's avatar; in a group, the groups it is addressed to and
     * then the other members, as overlapping tiles of one size, the first few
     * shown and the rest counted.
     */
    avatar(): Mithril.Children;
    /**
     * Who the conversation is with: the other member, with their badges, or a
     * group's title and how many are in it, which opens the list of them.
     */
    info(): Mithril.Children;
    /**
     * Whether to say the other member can't reply: they can't send messages, and
     * the viewer can't send here either. Not to viewers who can't send at all,
     * who aren't told whether anyone else can. Never in a group, where the
     * others still can.
     */
    recipientCannotReply(): boolean;
    actionItems(): ItemList<Mithril.Children>;
    controlItems(): ItemList<Mithril.Children>;
    /** Leaves the group, once the member has confirmed, and closes it. */
    leave(): Promise<void>;
}
