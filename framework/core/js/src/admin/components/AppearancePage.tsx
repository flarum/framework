import app from '../../admin/app';
import Button from '../../common/components/Button';
import EditCustomCssModal from './EditCustomCssModal';
import EditCustomHeaderModal from './EditCustomHeaderModal';
import EditCustomFooterModal from './EditCustomFooterModal';
import UploadImageButton from '../../common/components/UploadImageButton';
import AdminPage from './AdminPage';
import ItemList from '../../common/utils/ItemList';
import type Mithril from 'mithril';
import type { IPageAttrs } from '../../common/components/Page';
import indexOnTab from '../utils/indexOnTab';
import type { GeneralIndexItem } from '../states/GeneralSearchIndex';
import type { SettingsTabConfig } from '../utils/AdminRegistry';
import ThemeMode, { ColorScheme, type ColorSchemeData } from '../../common/components/ThemeMode';
import Switch from '../../common/components/Switch';
import FormGroup from '../../common/components/FormGroup';
import Icon from '../../common/components/Icon';
import AppIconPreview from './AppIconPreview';
import FaviconPreview from './FaviconPreview';
import SplashScreenPreview from './SplashScreenPreview';
import BasicsPage, { type HomePageItem } from './BasicsPage';
import extractText from '../../common/utils/extractText';

export default class AppearancePage extends AdminPage {
  headerInfo() {
    return {
      className: 'AppearancePage',
      icon: 'fas fa-paint-brush',
      title: app.translator.trans('core.admin.appearance.title'),
      description: app.translator.trans('core.admin.appearance.description'),
    };
  }

  content(vnode: Mithril.Vnode<IPageAttrs, this>) {
    return [this.pageTabs(vnode)];
  }

  settingsTabs(): SettingsTabConfig[] {
    return [
      {
        id: 'theme-options',
        icon: 'fas fa-sliders-h',
        label: app.translator.trans('core.admin.appearance.sections.theme_options.label'),
        items: ['theme-options'],
      },
      {
        id: 'colors',
        icon: 'fas fa-palette',
        label: app.translator.trans('core.admin.appearance.colors_heading'),
        items: ['colors'],
      },
      {
        id: 'color-schemes',
        icon: 'fas fa-circle-half-stroke',
        label: app.translator.trans('core.admin.appearance.sections.color_schemes.label'),
        items: ['color-schemes'],
      },
      {
        id: 'logos',
        icon: 'fas fa-image',
        label: app.translator.trans('core.admin.appearance.sections.logos.label'),
        items: ['branding'],
      },
      {
        id: 'custom-code',
        icon: 'fas fa-code',
        label: app.translator.trans('core.admin.appearance.sections.custom_code.label'),
        items: ['custom-code'],
      },
    ];
  }

  pageItems() {
    return this.contentItems();
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    const themeOptions = this.itemSections(this.themeOptionItems(), [
      {
        id: 'appearance-theme-options',
        items: ['phone-header-logo'],
      },
    ]);

    const colors = this.itemSections(this.colorItems(), [
      {
        id: 'appearance-colors',
        description: app.translator.trans('core.admin.appearance.colors_text'),
        items: ['theme-colors', 'colored-header'],
      },
      {
        id: 'appearance-color-schemes',
        description: app.translator.trans('core.admin.appearance.sections.color_schemes.description'),
        items: ['theme-modes', 'allow-user-color-scheme', 'show-theme-selector'],
      },
    ]);

    const branding = this.itemSections(this.brandingItems(), [
      {
        id: 'appearance-logos',
        description: app.translator.trans('core.admin.appearance.sections.logos.description'),
        items: ['logo', 'logo-dark-mode', 'email-logo', 'email-logo-height', 'favicon', 'app-icon', 'app-icon-background', 'splash-screen'],
      },
      {
        id: 'appearance-custom-code',
        description: app.translator.trans('core.admin.appearance.sections.custom_code.description'),
        items: ['custom-header', 'custom-footer', 'custom-css'],
      },
    ]);

    const add = (key: string, sections: ItemList<Mithril.Children>, ids: string[], priority: number) => {
      const content = ids.filter((id) => sections.has(id)).map((id) => sections.get(id));

      if (content.length) items.add(key, content, priority);
    };

    add('theme-options', themeOptions, ['ungrouped', 'appearance-theme-options'], 110);
    add('colors', colors, ['ungrouped', 'appearance-colors'], 100);
    add('color-schemes', colors, ['appearance-color-schemes'], 95);
    add('branding', branding, ['ungrouped', 'appearance-logos'], 90);
    add('custom-code', branding, ['appearance-custom-code'], 80);

    return items;
  }

  themeOptionItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('phone-header-logo', this.phoneHeaderLogo(), 100);

    return items;
  }

  brandingItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'logo',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.logo_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.logo_text')}</div>
        <UploadImageButton
          name="logo"
          routePath="logo"
          value={app.data.settings.logo_path}
          url={app.forum.attribute('logoUrl')}
          {...this.themeImage('logo')}
        />
      </div>,
      100
    );

    items.add(
      'logo-dark-mode',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.logo_dark_mode_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.logo_dark_mode_text')}</div>
        <UploadImageButton
          name="logo-dark-mode"
          routePath="logo-dark-mode"
          value={app.data.settings.logo_dark_mode_path}
          url={app.forum.attribute('logoDarkModeUrl')}
          {...this.themeImage('logo_dark_mode')}
        />
      </div>,
      99
    );

    items.add(
      'email-logo',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.email_logo_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.email_logo_text')}</div>
        <UploadImageButton
          name="email-logo"
          routePath="email-logo"
          value={app.data.settings.email_logo_path}
          url={app.forum.attribute('emailLogoUrl')}
          {...this.themeImage('email_logo')}
        />
      </div>,
      95
    );

    items.add(
      'email-logo-height',
      this.buildSettingComponent({
        type: 'number',
        setting: 'email_logo_height',
        label: app.translator.trans('core.admin.appearance.email_logo_height_label'),
        help: app.translator.trans('core.admin.appearance.email_logo_height_help'),
        placeholder: '60',
        min: 20,
        max: 100,
      }),
      94
    );

    items.add(
      'favicon',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.favicon_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.favicon_text')}</div>
        <UploadImageButton
          name="favicon"
          routePath="favicon"
          value={app.data.settings.favicon_path}
          url={app.forum.attribute('faviconUrl')}
          {...this.themeImage('favicon')}
        />
        <FaviconPreview />
      </div>,
      90
    );

    items.add(
      'app-icon',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.app_icon_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.app_icon_text')}</div>
        <UploadImageButton
          name="app-icon"
          routePath="app-icon"
          value={app.data.settings.app_icon_path}
          url={app.forum.attribute('appIconUrl')}
          {...this.themeImage('app_icon')}
        />
        <AppIconPreview />
      </div>,
      85
    );

    if (!('app_icon' in this.themeImages())) {
      items.add(
        'app-icon-background',
        <div className="AppearancePage-appIconBackground">
          {this.buildSettingComponent({
            type: 'color-preview',
            setting: 'app_icon_background',
            label: app.translator.trans('core.admin.appearance.app_icon_background_label'),
            help: app.translator.trans('core.admin.appearance.app_icon_background_help'),
          })}
        </div>,
        84
      );
    }

    items.add(
      'splash-screen',
      <div className="AppearancePage-splashScreen">
        {this.openAsApp()}
        {this.buildSettingComponent({
          type: 'select',
          setting: 'app_start_page',
          label: app.translator.trans('core.admin.appearance.app_start_page_label'),
          help: app.translator.trans('core.admin.appearance.app_start_page_help'),
          options: this.startPageOptions(),
          default: '',
        })}
        {this.buildSettingComponent({
          type: 'color-preview',
          setting: 'splash_screen_background',
          label: app.translator.trans('core.admin.appearance.splash_screen_background_label'),
          help: app.translator.trans('core.admin.appearance.splash_screen_background_help'),
          placeholder: app.forum.attribute<string>('splashScreenBackground'),
        })}
        <SplashScreenPreview />
      </div>,
      83
    );

    items.add(
      'custom-header',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.custom_header_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.custom_header_text')}</div>
        <Button className="Button" onclick={() => app.modal.show(EditCustomHeaderModal)}>
          {app.translator.trans('core.admin.appearance.edit_header_button')}
        </Button>
      </div>,
      80
    );

    items.add(
      'custom-footer',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.custom_footer_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.custom_footer_text')}</div>
        <Button className="Button" onclick={() => app.modal.show(EditCustomFooterModal)}>
          {app.translator.trans('core.admin.appearance.edit_footer_button')}
        </Button>
      </div>,
      70
    );

    items.add(
      'custom-css',
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.appearance.custom_styles_heading')}</label>
        <div className="helpText">{app.translator.trans('core.admin.appearance.custom_styles_text')}</div>
        <Button className="Button" onclick={() => app.modal.show(EditCustomCssModal)}>
          {app.translator.trans('core.admin.appearance.edit_css_button')}
        </Button>
      </div>,
      60
    );

    return items;
  }

  /**
   * The images a theme sets with the Theme extender, with the title of the
   * extension that set each one.
   */
  themeImages(): Record<string, string | null> {
    return (app.data.themeImages as Record<string, string | null> | undefined) ?? {};
  }

  themeImage(name: string): { lockedBy?: string | null } {
    const themeImages = this.themeImages();

    return name in themeImages ? { lockedBy: themeImages[name] } : {};
  }

  phoneHeaderLogo(): Mithril.Children {
    const forced = app.data.themePhoneHeaderLogo as { show: boolean; owner: string | null } | null | undefined;

    return this.themeSwitch(
      'phone_header_logo',
      app.translator.trans('core.admin.appearance.phone_header_logo_label'),
      app.translator.trans('core.admin.appearance.phone_header_logo_help'),
      forced && { state: forced.show, owner: forced.owner }
    );
  }

  openAsApp(): Mithril.Children {
    const forced = app.data.themeOpenAsApp as { open: boolean; owner: string | null } | null | undefined;

    return this.themeSwitch(
      'open_as_app',
      app.translator.trans('core.admin.appearance.open_as_app_label'),
      app.translator.trans('core.admin.appearance.open_as_app_help'),
      forced && { state: forced.open, owner: forced.owner }
    );
  }

  /**
   * A switch that is locked while an extension decides it with the Theme extender.
   */
  themeSwitch(
    setting: string,
    label: Mithril.Children,
    help: Mithril.Children,
    forced: { state: boolean; owner: string | null } | null | undefined
  ): Mithril.Children {
    if (!forced) {
      return this.buildSettingComponent({ type: 'switch', setting, label, help });
    }

    return (
      <FormGroup
        type="switch"
        label={label}
        state={forced.state}
        disabled={true}
        help={[
          <p>{help}</p>,
          <p>
            <Icon name="fas fa-lock" />{' '}
            {forced.owner
              ? app.translator.trans('core.admin.upload_image.set_by_extension_text', { extension: forced.owner })
              : app.translator.trans('core.admin.upload_image.set_in_code_text')}
          </p>,
        ]}
      />
    );
  }

  /**
   * The pages the installed app can open to: the forum's home page, or one of
   * the pages it can be set to.
   */
  startPageOptions(): Record<string, string> {
    const options: Record<string, string> = {
      '': extractText(app.translator.trans('core.admin.appearance.app_start_page_options.home_page')),
    };

    BasicsPage.homePageItems()
      .toArray()
      .forEach((item: HomePageItem) => {
        options[item.path] = extractText(item.label);
      });

    return options;
  }

  colorItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'theme-colors',
      <div className="AppearancePage-colors-input">
        {this.buildSettingComponent({
          type: 'color-preview',
          setting: 'theme_primary_color',
          placeholder: '#aaaaaa',
          ariaLabel: app.translator.trans('core.admin.appearance.colors_primary_label'),
        })}
        {this.buildSettingComponent({
          type: 'color-preview',
          setting: 'theme_secondary_color',
          placeholder: '#aaaaaa',
          ariaLabel: app.translator.trans('core.admin.appearance.colors_secondary_label'),
        })}
      </div>,
      70
    );

    items.add(
      'colored-header',
      this.buildSettingComponent({
        type: 'switch',
        setting: 'theme_colored_header',
        label: app.translator.trans('core.admin.appearance.colored_header_label'),
        onchange: (value: boolean) => {
          this.setting('theme_colored_header')(value ? '1' : '0');
          app.setColoredHeader(value);
        },
      }),
      65
    );

    items.add('theme-modes', this.colorSchemes(), 60);

    items.add(
      'allow-user-color-scheme',
      this.buildSettingComponent({
        type: 'switch',
        setting: 'allow_user_color_scheme',
        label: app.translator.trans('core.admin.appearance.allow_user_color_scheme_label'),
        help: app.translator.trans('core.admin.appearance.allow_user_color_scheme_help'),
      }),
      58
    );

    if (this.usersCanChooseColorScheme()) {
      items.add(
        'show-theme-selector',
        this.buildSettingComponent({
          type: 'switch',
          setting: 'show_theme_selector',
          label: app.translator.trans('core.admin.appearance.show_theme_selector_label'),
          help: app.translator.trans('core.admin.appearance.show_theme_selector_help'),
        }),
        55
      );
    }

    return items;
  }

  usersCanChooseColorScheme(): boolean {
    const value: unknown = this.setting('allow_user_color_scheme')();

    return !!value && value !== '0';
  }

  colorSchemes(): Mithril.Children {
    const usersCanChoose = this.usersCanChooseColorScheme();

    return (
      <div
        className="Form-group"
        role="group"
        aria-labelledby="color-schemes-label"
        aria-describedby={usersCanChoose ? 'color-schemes-help' : undefined}
      >
        <label id="color-schemes-label">
          {usersCanChoose
            ? app.translator.trans('core.admin.appearance.offered_color_schemes.label')
            : app.translator.trans('core.admin.appearance.color_scheme_label')}
        </label>
        {usersCanChoose && (
          <div id="color-schemes-help" className="helpText">
            {app.translator.trans('core.admin.appearance.offered_color_schemes.help')}
          </div>
        )}
        <div className="ThemeMode-list AppearancePage-colorSchemes">{this.colorSchemeItems().toArray()}</div>
      </div>
    );
  }

  colorSchemeItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    ThemeMode.colorSchemes.forEach((scheme, index) => {
      items.add(
        scheme.id,
        <div className="AppearancePage-colorScheme">
          <ThemeMode
            mode={scheme.id}
            label={this.colorSchemeLabel(scheme)}
            onclick={() => {
              this.setting('color_scheme')(scheme.id);

              app.setColorScheme(scheme.id);
            }}
            selected={this.setting('color_scheme')() === scheme.id}
          />
          {this.usersCanChooseColorScheme() && this.colorSchemeOffer(scheme)}
        </div>,
        ThemeMode.colorSchemes.length - index
      );
    });

    return items;
  }

  colorSchemeOffer(scheme: ColorSchemeData): Mithril.Children {
    const note = this.fixedColorSchemeNote(scheme.id);

    if (note) return <div className="AppearancePage-colorScheme-note helpText">{note}</div>;

    return (
      <Switch
        state={!this.disabledColorSchemes().includes(scheme.id)}
        onchange={(offered: boolean) => this.setColorSchemeAvailable(scheme.id, offered)}
        inputAttrs={{
          'aria-label': extractText(
            app.translator.trans('core.admin.appearance.offered_color_schemes.offer_scheme_label', { scheme: this.colorSchemeLabel(scheme) })
          ),
        }}
      >
        {app.translator.trans('core.admin.appearance.offered_color_schemes.offer_label')}
      </Switch>
    );
  }

  /**
   * Why a scheme is always or never offered, because of the other choices on
   * this page. `null` when it is up to the admin. The server applies the same
   * rules in `Flarum\Frontend\ColorSchemes::disabled()`.
   */
  fixedColorSchemeNote(scheme: string): Mithril.Children {
    const forumDefault = this.setting('color_scheme')();
    const followsSystem: string[] = [ColorScheme.Light, ColorScheme.Dark];

    if (scheme === forumDefault) {
      return app.translator.trans('core.admin.appearance.offered_color_schemes.default_text');
    }

    if (forumDefault === ColorScheme.Auto && followsSystem.includes(scheme)) {
      return app.translator.trans('core.admin.appearance.offered_color_schemes.needed_by_default_text');
    }

    if (scheme === ColorScheme.Auto && followsSystem.some((id) => id !== forumDefault && this.disabledColorSchemes().includes(id))) {
      return app.translator.trans('core.admin.appearance.offered_color_schemes.needs_light_and_dark_text');
    }

    return null;
  }

  disabledColorSchemes(): string[] {
    try {
      const schemes = JSON.parse(this.setting('disabled_color_schemes')() || '[]');

      return Array.isArray(schemes) ? schemes : [];
    } catch (e) {
      return [];
    }
  }

  setColorSchemeAvailable(scheme: string, available: boolean): void {
    const others = this.disabledColorSchemes().filter((id) => id !== scheme);

    this.setting('disabled_color_schemes')(JSON.stringify(available ? others : [...others, scheme].sort()));
  }

  colorSchemeLabel(scheme: ColorSchemeData): Mithril.Children {
    return scheme.label || app.translator.trans('core.admin.appearance.color_schemes.' + scheme.id.replace('-', '_') + '_mode_label');
  }

  onsaved() {
    window.location.reload();
  }

  static register() {
    app.generalIndex.group('core-appearance', {
      label: app.translator.trans('core.admin.appearance.title', {}, true),
      icon: {
        name: 'fas fa-paint-brush',
      },
      link: app.route('appearance'),
    });

    const index = (tab: string, label: string, items: GeneralIndexItem[]) =>
      app.generalIndex.for('core-appearance').add('settings', indexOnTab('appearance', tab, label, items));

    index('theme-options', app.translator.trans('core.admin.appearance.sections.theme_options.label', {}, true), [
      {
        id: 'phone_header_logo',
        label: app.translator.trans('core.admin.appearance.phone_header_logo_label', {}, true),
        help: app.translator.trans('core.admin.appearance.phone_header_logo_help', {}, true),
      },
    ]);

    index('colors', app.translator.trans('core.admin.appearance.colors_heading', {}, true), [
      {
        id: 'colors_heading',
        label: app.translator.trans('core.admin.appearance.colors_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.colors_text', {}, true),
      },
      {
        id: 'colored_header',
        label: app.translator.trans('core.admin.appearance.colored_header_label', {}, true),
      },
    ]);

    index('color-schemes', app.translator.trans('core.admin.appearance.sections.color_schemes.label', {}, true), [
      {
        id: 'color_scheme',
        label: app.translator.trans('core.admin.appearance.color_scheme_label', {}, true),
      },
      {
        id: 'allow_user_color_scheme',
        label: app.translator.trans('core.admin.appearance.allow_user_color_scheme_label', {}, true),
        help: app.translator.trans('core.admin.appearance.allow_user_color_scheme_help', {}, true),
      },
      {
        id: 'offered_color_schemes',
        label: app.translator.trans('core.admin.appearance.offered_color_schemes.label', {}, true),
        help: app.translator.trans('core.admin.appearance.offered_color_schemes.help', {}, true),
        visible: () => !!Number(app.data.settings.allow_user_color_scheme),
      },
      {
        id: 'show_theme_selector',
        label: app.translator.trans('core.admin.appearance.show_theme_selector_label', {}, true),
        help: app.translator.trans('core.admin.appearance.show_theme_selector_help', {}, true),
        visible: () => !!Number(app.data.settings.allow_user_color_scheme),
      },
    ]);

    index('logos', app.translator.trans('core.admin.appearance.sections.logos.label', {}, true), [
      {
        id: 'logo_heading',
        label: app.translator.trans('core.admin.appearance.logo_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.logo_text', {}, true),
      },
      {
        id: 'email_logo_heading',
        label: app.translator.trans('core.admin.appearance.email_logo_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.email_logo_text', {}, true),
      },
      {
        id: 'email_logo_height',
        label: app.translator.trans('core.admin.appearance.email_logo_height_label', {}, true),
        help: app.translator.trans('core.admin.appearance.email_logo_height_help', {}, true),
      },
      {
        id: 'favicon_heading',
        label: app.translator.trans('core.admin.appearance.favicon_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.favicon_text', {}, true),
      },
      {
        id: 'app_icon_heading',
        label: app.translator.trans('core.admin.appearance.app_icon_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.app_icon_text', {}, true),
      },
      {
        id: 'open_as_app',
        label: app.translator.trans('core.admin.appearance.open_as_app_label', {}, true),
        help: app.translator.trans('core.admin.appearance.open_as_app_help', {}, true),
      },
      {
        id: 'app_start_page',
        label: app.translator.trans('core.admin.appearance.app_start_page_label', {}, true),
        help: app.translator.trans('core.admin.appearance.app_start_page_help', {}, true),
      },
    ]);

    index('custom-code', app.translator.trans('core.admin.appearance.sections.custom_code.label', {}, true), [
      {
        id: 'custom_header_heading',
        label: app.translator.trans('core.admin.appearance.custom_header_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.custom_header_text', {}, true),
      },
      {
        id: 'custom_footer_heading',
        label: app.translator.trans('core.admin.appearance.custom_footer_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.custom_footer_text', {}, true),
      },
      {
        id: 'custom_styles_heading',
        label: app.translator.trans('core.admin.appearance.custom_styles_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.custom_styles_text', {}, true),
      },
    ]);
  }
}
