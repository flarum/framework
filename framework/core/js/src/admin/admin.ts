import '../common/common';

import './utils/saveSettings';
import './utils/AdminRegistry';
import './utils/isExtensionEnabled';
import './utils/getCategorizedExtensions';

import './components/SettingDropdown';
import './components/EditCustomFooterModal';
import './components/SessionDropdown';
import './components/HeaderPrimary';
import './components/AdminPage';
import './components/AppearancePage';
import './components/StatusWidget';
import './components/ExtensionsWidget';
import './components/HeaderSecondary';
import './components/SettingsModal';
import './components/DashboardWidget';
import './components/ExtensionPage';
import './components/ExtensionLinkButton';
import './components/PermissionGrid';
import './components/ExtensionPermissionGrid';
import './components/MailPage';
import './components/LoadingModal';
import './components/DashboardPage';
import './components/BasicsPage';
import './components/FormSectionGroup';
import './components/UserListPage';
import './components/AccessTokenListPage';
import './components/EditCustomHeaderModal';
import './components/PermissionsPage';
import './components/PermissionDropdown';
import './components/AdminNav';
import './components/AdminHeader';
import './components/EditCustomCssModal';
import './components/EditGroupModal';
import './components/CreateUserModal';
import './components/AnnouncementsWidget';
import './components/AnnouncementList';
import './components/AnnouncementItem';

// For extensions' input renderers; the other input modules load on demand.
import '../common/resource/inputs/formGroup';
import '../common/resource/field';

import './resource/definitions/UsersDefinition';
import './resource/definitions/GroupsDefinition';
import './resource/definitions/AccessTokensDefinition';
import './resources';
import './routes';
import './AdminApplication';
