import AdminApplication from './AdminApplication';
import DashboardPage from './components/DashboardPage';
import BasicsPage from './components/BasicsPage';
import PermissionsPage from './components/PermissionsPage';
import AppearancePage from './components/AppearancePage';
import MailPage from './components/MailPage';
import UserListPage from './components/UserListPage';
import AccessTokenListPage from './components/AccessTokenListPage';
import GroupListPage from './components/GroupListPage';
import ExtensionPage from './components/ExtensionPage';
import TabbedPageResolver from './resolvers/TabbedPageResolver';
import ExtensionPageResolver from './resolvers/ExtensionPageResolver';
import AdvancedPage from './components/AdvancedPage';

/**
 * Helper functions to generate URLs to admin pages.
 */
export interface AdminRoutes {}

/**
 * The `routes` initializer defines the forum app's routes.
 */
export default function (app: AdminApplication) {
  app.routes = {
    dashboard: { path: '/', component: DashboardPage },
    basics: { path: '/basics', component: BasicsPage, resolverClass: TabbedPageResolver },
    permissions: { path: '/permissions', component: PermissionsPage },
    appearance: { path: '/appearance', component: AppearancePage, resolverClass: TabbedPageResolver },
    mail: { path: '/mail', component: MailPage, resolverClass: TabbedPageResolver },
    users: { path: '/users', component: UserListPage },
    accessTokens: { path: '/access-tokens', component: AccessTokenListPage },
    groups: { path: '/groups', component: GroupListPage },
    advanced: { path: '/advanced', component: AdvancedPage, resolverClass: TabbedPageResolver },
    extension: { path: '/extension/:id', component: ExtensionPage, resolverClass: ExtensionPageResolver },
  };
}
