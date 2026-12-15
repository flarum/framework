import IExtender, { IExtensionModule } from './IExtender';
import type Component from '../Component';
import type ForumApplication from '../../forum/ForumApplication';
import type { NotificationGroupResolver } from '../../forum/ForumApplication';
import type { NewComponent } from '../Application';

export default class Notification implements IExtender<ForumApplication> {
  private notificationComponents: Record<string, new () => Component> = {};
  private notificationGroups: Record<string, NotificationGroupResolver> = {};

  /**
   * Register a new notification component type.
   *
   * @param name The name of the notification type.
   * @param component The component class to render the notification.
   */
  add(name: string, component: NewComponent<any>): Notification {
    this.notificationComponents[name] = component;

    return this;
  }

  /**
   * List a notification type in a group of its own instead of with its
   * discussion. The resolver runs when the list is drawn; when it returns
   * nothing, the notification is listed with its discussion, or under the
   * forum title if it has none.
   */
  group(name: string, resolver: NotificationGroupResolver): Notification {
    this.notificationGroups[name] = resolver;

    return this;
  }

  extend(app: ForumApplication, extension: IExtensionModule): void {
    Object.assign(app.notificationComponents, this.notificationComponents);
    Object.assign(app.notificationGroups, this.notificationGroups);
  }
}
