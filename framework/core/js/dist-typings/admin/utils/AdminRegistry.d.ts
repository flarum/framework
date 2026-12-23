import type Mithril from 'mithril';
import ItemList from '../../common/utils/ItemList';
import { SettingsComponentOptions } from '../components/AdminPage';
import ExtensionPage, { ExtensionPageAttrs } from '../components/ExtensionPage';
import type { PermissionConfig, PermissionType } from '../components/PermissionGrid';
import { type SectionGroup } from './groupBySection';
export type SettingConfigInput = SettingsComponentOptions | ((() => Mithril.Children) & {
    section?: string;
});
export type SettingConfigInternal = SettingsComponentOptions | ((() => Mithril.Children) & {
    setting: string;
    section?: string;
});
/**
 * A group of settings on an extension's settings page.
 */
export type SettingsSectionConfig = {
    id: string;
    /** Leave it out when the section is what its tab is named after. */
    label?: Mithril.Children;
    description?: Mithril.Children;
    icon?: string;
    /** The tab this section belongs to. Defaults to the first tab when the page has tabs. */
    tab?: string;
};
/**
 * A tab on an extension's settings page.
 */
export type SettingsTabConfig = {
    id: string;
    label: Mithril.Children;
    icon?: string;
    /** On a page built from an item list (see `AdminPage.pageItems()`), the keys of the items the tab holds. */
    items?: string[];
};
export type SettingLocation = {
    tab?: SettingsTabConfig;
    section?: SettingsSectionConfig;
};
export type CustomExtensionPage<Attrs extends ExtensionPageAttrs = ExtensionPageAttrs> = new () => ExtensionPage<Attrs>;
export type ExtensionConfig = {
    settings?: ItemList<SettingConfigInternal>;
    sections?: ItemList<SettingsSectionConfig>;
    tabs?: ItemList<SettingsTabConfig>;
    permissions?: {
        view?: ItemList<PermissionConfig>;
        start?: ItemList<PermissionConfig>;
        reply?: ItemList<PermissionConfig>;
        moderate?: ItemList<PermissionConfig>;
    };
    page?: CustomExtensionPage;
};
type InnerDataNoActiveExtension = {
    currentExtension: null;
    data: {
        [key: string]: ExtensionConfig | undefined;
    };
};
type InnerDataActiveExtension = {
    currentExtension: string;
    data: {
        [key: string]: ExtensionConfig;
    };
};
export default class AdminRegistry {
    protected state: InnerDataActiveExtension | InnerDataNoActiveExtension;
    /**
     * This function simply takes the extension id
     *
     * @example
     * app.registry.for('flarum-tags')
     *
     * flarum/flags -> flarum-flags | acme/extension -> acme-extension
     */
    for(extension: string): this;
    /**
     * This function registers your settings with Flarum
     *
     * It takes either a settings object or a callback.
     *
     * @example
     *
     * .registerSetting({
     *   setting: 'flarum-flags.guidelines_url',
     *   type: 'text', // This will be inputted into the input tag for the setting (text/number/etc)
     *   label: app.translator.trans('flarum-flags.admin.settings.guidelines_url_label')
     * }, 15) // priority is optional (ItemList)
     */
    registerSetting(content: SettingConfigInput, priority?: number, key?: string | null): this;
    /**
     * This function allows you to change the configuration of a setting.
     */
    setSetting(key: string, content: SettingConfigInput | ((original: SettingConfigInput) => SettingConfigInput)): this;
    /**
     * This function allows you to change the priority of a setting.
     */
    setSettingPriority(key: string, priority: number): this;
    /**
     * This function allows you to remove a setting.
     */
    removeSetting(key: string): this;
    /**
     * Registers a titled group of settings. Settings join it through their `section` key.
     *
     * @example
     *
     * .registerSection({
     *   id: 'notifications',
     *   label: app.translator.trans('acme-foo.admin.settings.notifications_heading'),
     *   description: app.translator.trans('acme-foo.admin.settings.notifications_text'),
     *   icon: 'fas fa-bell',
     * }, 50)
     */
    registerSection(content: SettingsSectionConfig, priority?: number): this;
    /**
     * Registers a tab on the extension's settings page. Sections join it through their `tab` key.
     *
     * Once a page has a tab, the extension's permissions move into a tab of their own.
     */
    registerTab(content: SettingsTabConfig, priority?: number): this;
    /**
     * This function registers your permission with Flarum
     *
     * @example
     *
     * .registerPermission('permissions', {
     *     icon: 'fas fa-flag',
     *     label: app.translator.trans('flarum-flags.admin.permissions.view_flags_label'),
     *     permission: 'discussion.viewFlags'
     * }, 'moderate', 65)
     */
    registerPermission(content: PermissionConfig, permissionType: PermissionType, priority?: number): this;
    /**
     * This function allows you to change the configuration of a permission.
     */
    setPermission(key: string, content: PermissionConfig | ((original: PermissionConfig) => PermissionConfig), permissionType: PermissionType): this;
    /**
     * This function allows you to change the priority of a permission.
     */
    setPermissionPriority(key: string, permissionType: PermissionType, priority: number): this;
    /**
     * This function allows you to remove a permission.
     */
    removePermission(key: string, permissionType: PermissionType): this;
    /**
     * Replace the default extension page with a custom component.
     * This component would typically extend ExtensionPage
     */
    registerPage(component: CustomExtensionPage): this;
    /**
     * Get an extension's registered settings
     */
    getSettings(extensionId: string): SettingConfigInternal[] | undefined;
    /**
     * Get an extension's registered settings sections, in priority order.
     */
    getSections(extensionId: string): SettingsSectionConfig[];
    /**
     * Get an extension's registered settings tabs, in priority order.
     */
    getTabs(extensionId: string): SettingsTabConfig[];
    /**
     * An extension's settings split into their sections, in display order.
     *
     * A setting without a known section joins the section of the setting before
     * it, so one added between two settings of a section stays where it was
     * shown before sections existed. Settings before the first sectioned one
     * form a leading group with a `null` section.
     */
    getSettingGroups(extensionId: string): SectionGroup<SettingConfigInternal>[];
    /**
     * Where a setting is shown on its extension's page: its section and the tab that section is on.
     *
     * Settings in the leading group, before any section, are shown on the first tab.
     */
    getSettingLocation(extensionId: string, setting: SettingConfigInput | SettingConfigInternal): SettingLocation;
    /**
     * Get an ItemList of all extensions' registered permissions
     */
    getAllPermissions(type: PermissionType): ItemList<PermissionConfig>;
    /**
     * Get a singular extension's registered permissions
     */
    getExtensionPermissions(extension: string, type: PermissionType): ItemList<PermissionConfig>;
    /**
     * Checks whether a given extension has registered permissions.
     */
    extensionHasPermissions(extension: string): boolean;
    /**
     * Returns an extension's custom page component if it exists.
     */
    getPage<Attrs extends ExtensionPageAttrs = ExtensionPageAttrs>(extension: string): CustomExtensionPage<Attrs> | undefined;
    getData(): {
        [key: string]: ExtensionConfig;
    } | {
        [key: string]: ExtensionConfig | undefined;
    };
}
export {};
