import type Mithril from 'mithril';

import app from '../app';
import Page, { IPageAttrs } from '../../common/components/Page';
import Button from '../../common/components/Button';
import classList from '../../common/utils/classList';
import Stream from '../../common/utils/Stream';
import saveSettings from '../utils/saveSettings';
import AdminHeader from './AdminHeader';
import FormGroup, { FieldComponentOptions } from '../../common/components/FormGroup';
import extractText from '../../common/utils/extractText';
import LoadingModal from './LoadingModal';
import Form from '../../common/components/Form';
import ItemList from '../../common/utils/ItemList';
import SettingsSection from './SettingsSection';
import Tabs, { type TabItem } from '../../common/components/Tabs';
import groupBySection from '../utils/groupBySection';
import type { SettingConfigInternal, SettingsSectionConfig, SettingsTabConfig } from '../utils/AdminRegistry';

export interface AdminHeaderOptions {
  title: Mithril.Children;
  description: Mithril.Children;
  icon: string;
  /**
   * Will be used as the class for the AdminPage.
   *
   * Will also be appended with `-header` and set as the class for the `AdminHeader` component.
   */
  className: string;
}

export type SettingsComponentOptions = FieldComponentOptions & {
  setting: string;
  /** The id of the settings section to show this setting in. */
  section?: string;
  json?: boolean;
  refreshAfterSaving?: boolean;
  /**
   * Optional: The URL to navigate to when this setting appears in admin search.
   * The default is the group link, then the page or extension route.
   */
  link?: string;
  /**
   * Optional: Show the setting only while this returns true. It's given the page, so it can
   * read other settings' unsaved values with `page.setting(key)()`. Hidden settings stay in
   * an extension page's Reset settings and in admin search, which links to their tab.
   */
  visibleWhen?: (page: AdminPage<any>) => boolean;
};

/**
 * Valid attrs that can be returned by the `headerInfo` function
 */
export type AdminHeaderAttrs = AdminHeaderOptions & Partial<Omit<Mithril.Attributes, 'class'>>;

export type SettingValue = string;
export type MutableSettings = Record<string, Stream<SettingValue>>;

export type SaveSubmitEvent = SubmitEvent & { redraw: boolean };

export default abstract class AdminPage<CustomAttrs extends IPageAttrs = IPageAttrs> extends Page<CustomAttrs> {
  /**
   * The id of the tab that holds the settings when a page registers no tabs of its own.
   */
  static DEFAULT_TAB = 'general';

  settings: MutableSettings = {};
  settingLabels: Record<string, Mithril.Children> = {};
  refreshAfterSaving: string[] = [];
  loading: boolean = false;

  /**
   * The open tab, when the page has tabs. Kept in the URL as `?tab=`.
   */
  activePageTab: string | null = null;

  /** The last `?tab=` this page was routed with. */
  protected requestedTab?: string;

  protected shownTab: string | null = null;

  /** The tab each setting's unsaved change was started on. */
  protected settingEditedOn = new Map<string, string>();

  /** `pageItems()` by tab, for the current redraw only: vnodes can't be reused in the next. */
  protected itemsByTab?: Map<string, Mithril.Children[]>;

  /** The value each setting started with on this page. */
  protected initialValues = new Map<string, string>();

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.requestedTab = (vnode.attrs as { tab?: string }).tab;
    this.activePageTab = this.requestedTab || null;
  }

  onbeforeupdate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onbeforeupdate(vnode);

    this.itemsByTab = undefined;

    const { tab } = vnode.attrs as { tab?: string };

    // A link to another tab of this page, such as a search result, updates the page instead of recreating it.
    // A link without a tab opens the first one.
    if (tab !== this.requestedTab) {
      this.activePageTab = tab || null;
    }

    this.requestedTab = tab;
  }

  view(vnode: Mithril.Vnode<CustomAttrs, this>): Mithril.Children {
    const className = classList('AdminPage', this.headerInfo().className);

    return (
      <div className={className}>
        {this.header(vnode)}
        <div className="container">{this.content(vnode)}</div>
      </div>
    );
  }

  /**
   * Returns the content of the AdminPage.
   */
  abstract content(vnode: Mithril.Vnode<CustomAttrs, this>): Mithril.Children;

  /**
   * Returns the submit button for this AdminPage.
   *
   * Calls `this.saveSettings` when the button is clicked.
   */
  submitButton(): Mithril.Children {
    return (
      <Button
        type="submit"
        onclick={this.saveSettings.bind(this)}
        className="Button Button--primary"
        loading={this.loading}
        disabled={!this.isChanged()}
      >
        {app.translator.trans('core.admin.settings.submit_button')}
      </Button>
    );
  }

  /**
   * Returns a button that opens a confirmation modal to delete all settings
   * tracked by this page from the database, reverting them to their PHP-side defaults.
   *
   * Calls can pass an explicit list of setting keys to reset; otherwise all keys
   * currently tracked in `this.settings` are used.
   */
  resetButton(
    settings: import('./ResetExtensionSettingsModal').ResetSettingItem[] = Object.keys(this.settings).map((key) => ({
      key,
      label: this.settingLabels[key],
    })),
    title?: string,
    extensionId?: string
  ): Mithril.Children {
    return (
      <Button
        className="Button Button--danger"
        onclick={() => app.modal.show(() => import('./ResetExtensionSettingsModal'), { settings, title, extensionId })}
      >
        {app.translator.trans('core.admin.extension.reset_settings.button')}
      </Button>
    );
  }

  /**
   * Returns the Header component for this AdminPage.
   */
  header(vnode: Mithril.Vnode<CustomAttrs, this>): Mithril.Children {
    const { title, className, ...headerAttrs } = this.headerInfo();

    return (
      <AdminHeader className={className ? `${className}-header` : undefined} {...headerAttrs}>
        {title}
      </AdminHeader>
    );
  }

  /**
   * Returns the options passed to the AdminHeader component.
   */
  headerInfo(): AdminHeaderAttrs {
    return {
      className: '',
      icon: '',
      title: '',
      description: '',
    };
  }

  /**
   * `buildSettingComponent` takes a settings object and turns it into a component.
   * Depending on the type of input, you can set the type to 'bool', 'select', or
   * any standard <input> type. Field attributes are forwarded to the `FormGroup`; the
   * search-only `link` option is not.
   *
   * Alternatively, you can pass a callback that will be executed in ExtensionPage's
   * context to include custom JSX elements.
   *
   * @example
   *
   * {
   *    setting: 'acme.checkbox',
   *    label: app.translator.trans('acme.admin.setting_label'),
   *    type: 'bool',
   *    help: app.translator.trans('acme.admin.setting_help'),
   *    className: 'Setting-item'
   * }
   *
   * @example
   *
   * {
   *    setting: 'acme.select',
   *    label: app.translator.trans('acme.admin.setting_label'),
   *    type: 'select',
   *    options: {
   *      'option1': 'Option 1 label',
   *      'option2': 'Option 2 label',
   *    },
   *    default: 'option1',
   * }
   *
   * @example
   *
   * () => {
   *   return <p>My cool component</p>;
   * }
   */
  buildSettingComponent(entry: ((this: this) => Mithril.Children) | SettingsComponentOptions): Mithril.Children {
    if (typeof entry === 'function') {
      return entry.call(this);
    }

    // Registry options, not FormGroup attrs.
    const { setting, section, json, refreshAfterSaving, link: _link, visibleWhen: _visibleWhen, ...attrs } = entry;

    // A keyed placeholder keeps keyed siblings from being mixed with an unkeyed `null`.
    if (!this.isSettingShown(entry)) return attrs.key == null ? null : m.fragment({ key: attrs.key }, []);

    const originalBidi: (value?: string) => any = this.setting(setting, (entry as any).default ?? '');
    let bidi: (value?: string) => any;

    if (json) {
      bidi = function (value?: string) {
        if (arguments.length) {
          originalBidi(JSON.stringify(value));
        }

        const v = originalBidi();

        if (v) {
          return JSON.parse(v);
        }

        return v;
      };
    } else {
      bidi = originalBidi;
    }

    if (refreshAfterSaving) {
      this.refreshAfterSaving.push(setting);
    }

    return <FormGroup stream={bidi} getSetting={this.setting.bind(this)} {...attrs} />;
  }

  /**
   * The AdminRegistry key whose registered settings this page shows: an
   * extension id, or a core page's key such as `core-basics`. `null` when the
   * page builds its settings itself.
   */
  settingsRegistryKey(): string | null {
    return null;
  }

  /**
   * The items a page shows in its tabs, for pages that build their content
   * themselves instead of registering settings. `settingsTabs()` says which tab
   * holds which keys. A tab shows either these or registered settings, not both.
   */
  pageItems(): ItemList<Mithril.Children> | null {
    return null;
  }

  /**
   * The items of `pageItems()` on a tab. An item no tab names, such as one another
   * extension added, joins the tab of the item before it.
   */
  protected pageItemsOn(tab: string): Mithril.Children[] {
    this.itemsByTab ??= this.groupPageItems();

    return this.itemsByTab.get(tab) ?? [];
  }

  /**
   * Whether a tab has items to show. Empty ones keep their place in `pageItemsOn()`,
   * so the items after them aren't mixed up in the redraw.
   */
  protected hasPageItems(tab: string): boolean {
    return this.pageItemsOn(tab).some((content) => content != null && content !== false);
  }

  protected groupPageItems(): Map<string, Mithril.Children[]> {
    const result = new Map<string, Mithril.Children[]>();
    const tabs = this.settingsTabs();
    const entries = Object.values(this.pageItems()?.toObject() ?? {}).sort((a, b) => b.priority - a.priority);

    groupBySection(
      entries,
      (entry) => tabs.find((t) => t.items?.includes(entry.itemName))?.id,
      tabs.map((t) => t.id)
    ).forEach((group) => {
      const tab = group.section ?? tabs[0]?.id;
      const contents = group.entries.map((entry) => entry.content as Mithril.Children);

      result.set(tab, [...(result.get(tab) ?? []), ...contents]);
    });

    return result;
  }

  /**
   * The tabs the page's settings are split into, in display order.
   */
  settingsTabs(): SettingsTabConfig[] {
    const key = this.settingsRegistryKey();

    return key ? app.registry.getTabs(key) : [];
  }

  /**
   * The page's tabs. Tabs with nothing in them are left out.
   *
   * To add a tab, add it here and render it in `pageTabContent()`.
   */
  pageTabItems(): ItemList<TabItem> {
    const items = new ItemList<TabItem>();
    const unsavedTabs = this.unsavedTabs();
    const tabs = this.settingsTabs();

    tabs.forEach((tab, index) => {
      if (!this.settingsGroups(tab.id).length && !this.hasPageItems(tab.id)) return;

      const unsaved = unsavedTabs.has(tab.id);

      items.add(
        tab.id,
        {
          id: tab.id,
          label: tab.label,
          icon: tab.icon,
          indicator: unsaved,
          indicatorLabel: unsaved ? extractText(app.translator.trans('core.admin.extension.unsaved_changes')) : undefined,
        },
        (tabs.length - index) * 10
      );
    });

    return items;
  }

  /**
   * Renders the tabs. A lone tab is shown without the tab bar.
   */
  pageTabs(vnode: Mithril.Vnode<CustomAttrs, this>, tabs: TabItem[] = this.pageTabItems().toArray(true)): Mithril.Children {
    if (!tabs.length) return this.settingsForm();

    const active = tabs.find((tab) => tab.id === this.activePageTab) ? this.activePageTab! : tabs[0].id;
    this.shownTab = active;

    const content = this.pageTabContent(active, vnode as Mithril.VnodeDOM<CustomAttrs, this>);

    if (tabs.length === 1) return content;

    return (
      <Tabs className="AdminPage-tabs" tabs={tabs} active={active} idPrefix={this.pageTabsIdPrefix()} onchange={this.changePageTab.bind(this)}>
        {/* Keyed, so one tab's fields aren't reused, with their state, for another's. */}
        {m.fragment({ key: active }, [content])}
      </Tabs>
    );
  }

  protected pageTabsIdPrefix(): string {
    return `${this.settingsRegistryKey() ?? this.attrs.routeName ?? 'page'}-settings`;
  }

  /**
   * The content of one tab. Override to render tabs added in `pageTabItems()`.
   */
  pageTabContent(tab: string, vnode: Mithril.VnodeDOM<CustomAttrs, this>): Mithril.Children {
    if (this.settingsGroups(tab).length) return this.settingsForm(tab);

    return (
      <Form className="AdminPage-settingsForm AdminPage-settingsForm--sectioned">
        {this.pageItemsOn(tab)}
        <div className="Form-group Form-controls">{this.settingsFormControls().toArray()}</div>
      </Form>
    );
  }

  changePageTab(tab: string) {
    this.activePageTab = tab;

    const url = this.pageTabUrl(tab);

    // Through the router rather than the history API, so its `tab` stays in step with the one shown
    // and a later link to another tab is noticed.
    if (url) m.route.set(url, undefined, { replace: true });
  }

  /**
   * The URL of a tab of this page, or `null` for a page that isn't on a route.
   * The page's route needs the `TabbedPageResolver`.
   */
  pageTabUrl(tab: string): string | null {
    const { routeName } = this.attrs;

    if (!routeName) return null;

    // `key` comes from the history state, not the URL.
    const { key, ...params } = m.route.param() as Record<string, unknown>;

    return app.route(routeName, { ...params, tab });
  }

  /**
   * The tabs holding settings with unsaved changes.
   *
   * Changes to settings the registry doesn't know about, such as those inside a
   * custom setting, count against the tab they were made on, or else the only tab
   * with custom settings.
   */
  unsavedTabs(): Set<string> {
    // A setting that was never saved counts as dirty from the start, but nobody has changed it yet.
    const dirty = Object.keys(this.dirty()).filter(
      (key) => app.data.settings[key] !== undefined || this.settings[key]() !== this.initialValues.get(key)
    );
    const result = new Set<string>();

    if (!dirty.length) return result;

    const tabOfKey = new Map<string, string>();
    const customTabs = new Set<string>();

    this.settingsTabs().forEach((tab) => {
      this.settingsGroups(tab.id).forEach((group) =>
        group.settings.forEach((setting) => {
          if (typeof setting === 'function') {
            customTabs.add(tab.id);
            return;
          }

          tabOfKey.set(setting.setting, tab.id);

          const nested = (setting as { textArea?: { setting?: string } }).textArea?.setting;
          if (nested) tabOfKey.set(nested, tab.id);
        })
      );
    });

    dirty.forEach((key) => {
      const tab = tabOfKey.get(key) ?? this.settingEditedOn.get(key) ?? (customTabs.size === 1 ? [...customTabs][0] : undefined);

      if (tab) result.add(tab);
    });

    return result;
  }

  /**
   * The registered settings, grouped into their sections, followed by the save controls.
   *
   * @param tab Only show the settings on this tab; `null` shows them all.
   */
  settingsForm(tab: string | null = null): Mithril.Children {
    const key = this.settingsRegistryKey();
    const groups = this.settingsGroups(tab);

    if (!key || !groups.length) return this.noSettingsMessage();

    const sectioned = app.registry.getSections(key).length > 0;

    return (
      <Form className={classList('AdminPage-settingsForm', sectioned && 'AdminPage-settingsForm--sectioned')}>
        {sectioned ? this.settingsSections(tab).toArray() : groups.flatMap((group) => group.settings).map(this.buildSettingComponent.bind(this))}
        <div className="Form-group Form-controls">{this.settingsFormControls().toArray()}</div>
      </Form>
    );
  }

  /**
   * The buttons under the settings form.
   */
  settingsFormControls(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('submit', this.submitButton(), 100);

    return items;
  }

  /**
   * Shown by `settingsForm()` when there are no settings to show.
   */
  noSettingsMessage(): Mithril.Children {
    return null;
  }

  /**
   * The registered settings on a tab, grouped into their sections, as one
   * `SettingsSection` each. Settings before the first section come first, without a heading.
   */
  settingsSections(tab: string | null = null): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const groups = this.settingsGroups(tab);

    groups.forEach(({ section, settings }, index) => {
      // An empty slot rather than none, so the sections after it keep their place in the redraw.
      if (!settings.some(this.isSettingShown.bind(this))) {
        items.add(section?.id ?? 'ungrouped', null, section ? groups.length - index : 1000);

        return;
      }

      if (!section) {
        items.add('ungrouped', <div className="AdminPage-ungrouped">{settings.map(this.buildSettingComponent.bind(this))}</div>, 1000);

        return;
      }

      items.add(
        section.id,
        <SettingsSection
          id={`${this.settingsRegistryKey()}-section-${section.id}`}
          label={section.label}
          description={section.description}
          icon={section.icon}
        >
          {settings.map(this.buildSettingComponent.bind(this))}
        </SettingsSection>,
        groups.length - index
      );
    });

    return items;
  }

  /**
   * Custom settings decide for themselves whether they render.
   */
  isSettingShown(setting: SettingConfigInternal): boolean {
    return typeof setting === 'function' || !setting.visibleWhen || setting.visibleWhen(this);
  }

  /**
   * The registered settings on a tab, in display order, split into their sections.
   *
   * @param tab `null` for every tab.
   */
  settingsGroups(tab: string | null = null): { section: SettingsSectionConfig | null; settings: SettingConfigInternal[] }[] {
    const key = this.settingsRegistryKey();

    if (!key) return [];

    const sections = app.registry.getSections(key);
    const tabs = app.registry.getTabs(key);
    const firstTab = tabs[0]?.id ?? AdminPage.DEFAULT_TAB;
    const tabOf = (section: SettingsSectionConfig | null) => (section?.tab && tabs.some((t) => t.id === section.tab) ? section.tab : firstTab);

    return app.registry
      .getSettingGroups(key)
      .map((group) => ({ section: sections.find((s) => s.id === group.section) ?? null, settings: group.entries }))
      .filter((group) => tab === null || tabOf(group.section) === tab);
  }

  /**
   * Renders an ItemList as titled sections, keeping the list's keys and priorities.
   *
   * Each section names the item keys it holds. An item it doesn't name, such as
   * one another extension added, joins the section of the item before it, so it
   * stays where it was shown before. Items before the first named one are shown
   * without a heading. A section's `footer` is shown after all of its items.
   *
   * @example
   * this.itemSections(this.brandingItems(), [
   *   { id: 'logos', label: app.translator.trans('acme.admin.logos'), items: ['logo', 'favicon'] },
   *   { id: 'code', label: app.translator.trans('acme.admin.code'), items: ['custom-css'] },
   * ]).toArray()
   */
  itemSections(
    items: ItemList<Mithril.Children>,
    sections: (SettingsSectionConfig & { items: string[]; footer?: Mithril.Children })[]
  ): ItemList<Mithril.Children> {
    const result = new ItemList<Mithril.Children>();
    const entries = Object.values(items.toObject()).sort((a, b) => b.priority - a.priority);
    const groups = groupBySection(
      entries,
      (entry) => sections.find((section) => section.items.includes(entry.itemName))?.id,
      sections.map((section) => section.id)
    );

    groups.forEach(({ section: id, entries }, index) => {
      const content = entries.map((entry) => entry.content as Mithril.Children);
      const section = sections.find((s) => s.id === id);
      const priority = groups.length - index;

      if (!section) {
        result.add('ungrouped', <div className="AdminPage-ungrouped">{content}</div>, priority);

        return;
      }

      result.add(
        section.id,
        <SettingsSection id={section.id} label={section.label} description={section.description} icon={section.icon}>
          {content}
          {section.footer}
        </SettingsSection>,
        priority
      );
    });

    return result;
  }

  /**
   * The id of the tab a registered setting is shown on.
   */
  settingsTabOf(setting: SettingConfigInternal): string {
    const key = this.settingsRegistryKey();

    return (key && app.registry.getSettingLocation(key, setting).tab?.id) || AdminPage.DEFAULT_TAB;
  }

  /**
   * Called when `saveSettings` completes successfully.
   */
  onsaved(): void {
    this.loading = false;

    app.alerts.show({ type: 'success' }, app.translator.trans('core.admin.settings.saved_message'));
  }

  /**
   * Called when `saveSettings` fails to complete.
   */
  onsavefailed(): void {
    this.loading = false;
  }

  /**
   * The `default` a registered setting declares, so a read of its value before it renders
   * (such as another setting's `visibleWhen`) starts from the same value it will show.
   */
  protected registeredDefault(key: string): string | undefined {
    const registryKey = this.settingsRegistryKey();
    const entry = registryKey ? app.registry.getSettings(registryKey)?.find((s) => typeof s !== 'function' && s.setting === key) : undefined;

    return entry && typeof entry !== 'function' ? (entry as { default?: string }).default : undefined;
  }

  /**
   * Returns a function that fetches the setting from the `app` global.
   *
   * An optional `label` can be provided to associate a human-readable label
   * with the setting key, which is used by `resetButton()` in the reset modal.
   */
  setting(key: string, fallback?: string, label?: Mithril.Children): Stream<string> {
    if (!this.settings[key]) {
      this.settings[key] = Stream<string>(app.data.settings[key] ?? fallback ?? this.registeredDefault(key) ?? '');
      this.trackEditedTab(key, this.settings[key]);
    }

    if (label !== undefined) {
      this.settingLabels[key] = label;
    }

    return this.settings[key];
  }

  protected trackEditedTab(key: string, stream: Stream<string>): void {
    let initial = true;
    let previous = stream();

    this.initialValues.set(key, previous);

    stream.map((value) => {
      // A change that starts from the saved value starts a new unsaved change, wherever the last one was.
      if (!initial && this.shownTab && (previous === app.data.settings[key] || !this.settingEditedOn.has(key))) {
        this.settingEditedOn.set(key, this.shownTab);
      }

      initial = false;
      previous = value;
    });
  }

  /**
   * Returns a map of settings keys to values which includes only those which have been modified but not yet saved.
   */
  dirty(): Record<string, string> {
    const dirty: Record<string, string> = {};

    Object.keys(this.settings).forEach((key) => {
      const value = this.settings[key]();

      if (value !== app.data.settings[key]) {
        dirty[key] = value;
      }
    });

    return dirty;
  }

  /**
   * Returns the number of settings that have been modified.
   */
  isChanged(): number {
    return Object.keys(this.dirty()).length;
  }

  /**
   * Saves the modified settings to the database.
   */
  saveSettings(e: SaveSubmitEvent) {
    e.preventDefault();

    app.alerts.clear();

    this.loading = true;

    const dirty = this.dirty();

    return saveSettings(dirty)
      .then(this.onsaved.bind(this))
      .then(() => {
        if (this.refreshAfterSaving.length && Object.keys(dirty).some((setting) => this.refreshAfterSaving.includes(setting))) {
          app.modal.show(LoadingModal);
          window.location.reload();
        }
      })
      .catch(this.onsavefailed.bind(this));
  }

  static modelLocale(): Record<string, string> {
    return {
      'Flarum\\Discussion\\Discussion': extractText(app.translator.trans('core.admin.models.discussions')),
      'Flarum\\User\\User': extractText(app.translator.trans('core.admin.models.users')),
      'Flarum\\Post\\Post': extractText(app.translator.trans('core.admin.models.posts')),
    };
  }
}
