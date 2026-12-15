/**
 * The `NotificationList` component displays a list of the logged-in user's
 * notifications, grouped by discussion unless their type registers a group.
 */
export default class NotificationList extends Component<import("../../common/Component").ComponentAttrs, undefined> {
    constructor();
    view(): JSX.Element;
    controlItems(): ItemList<any>;
    content(state: any): any[] | null;
    /**
     * Sort notifications into groups, in the order each group first appears.
     */
    groups(notifications: any): any[];
    groupFor(notification: any): {
        key: string;
        label: import("mithril").Children;
        href?: string;
        badges?: import("mithril").Children[];
        discussion?: undefined;
    } | {
        key: string;
        discussion: any;
        label?: undefined;
    } | {
        key: string;
        label: unknown;
        discussion?: undefined;
    };
    groupHeader(group: any): any;
}
import Component from '../../common/Component';
import ItemList from '../../common/utils/ItemList';
