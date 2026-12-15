import IExtender, { IExtensionModule } from './IExtender';
import type ForumApplication from '../../forum/ForumApplication';
import type { NotificationGroupResolver } from '../../forum/ForumApplication';
import type { NewComponent } from '../Application';
export default class Notification implements IExtender<ForumApplication> {
    private notificationComponents;
    private notificationGroups;
    /**
     * Register a new notification component type.
     *
     * @param name The name of the notification type.
     * @param component The component class to render the notification.
     */
    add(name: string, component: NewComponent<any>): Notification;
    /**
     * List a notification type in a group of its own instead of with its
     * discussion. The resolver runs when the list is drawn; when it returns
     * nothing, the notification is listed with its discussion, or under the
     * forum title if it has none.
     */
    group(name: string, resolver: NotificationGroupResolver): Notification;
    extend(app: ForumApplication, extension: IExtensionModule): void;
}
