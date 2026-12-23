import app from '../../admin/app';
import Button from '../../common/components/Button';
import EditCustomCssModal from './EditCustomCssModal';
import EditCustomHeaderModal from './EditCustomHeaderModal';
import EditCustomFooterModal from './EditCustomFooterModal';
import UploadImageButton from '../../common/components/UploadImageButton';
import AdminPage from './AdminPage';
import ItemList from '../../common/utils/ItemList';
import type Mithril from 'mithril';
import Form from '../../common/components/Form';
import SettingsSection from './SettingsSection';
import ThemeMode, { ColorScheme, type ColorSchemeData } from '../../common/components/ThemeMode';
import Switch from '../../common/components/Switch';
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

  content() {
    return this.contentItems().toArray();
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'colors',
      <Form className="AdminPage-settingsForm--sectioned">
        <SettingsSection
          className="AppearancePage-colors"
          id="appearance-colors"
          icon="fas fa-palette"
          label={app.translator.trans('core.admin.appearance.colors_heading')}
          description={app.translator.trans('core.admin.appearance.colors_text')}
        >
          {this.colorItems().toArray()}
        </SettingsSection>
      </Form>,
      100
    );

    items.add(
      'branding',
      <Form className="AdminPage-settingsForm--sectioned">
        {this.itemSections(this.brandingItems(), [
          {
            id: 'appearance-logos',
            icon: 'fas fa-image',
            label: app.translator.trans('core.admin.appearance.sections.logos.label'),
            description: app.translator.trans('core.admin.appearance.sections.logos.description'),
            items: ['logo', 'logo-dark-mode', 'email-logo', 'favicon', 'app-icon', 'app-icon-background', 'splash-screen'],
            footer: <div className="Form-group">{this.submitButton()}</div>,
          },
          {
            id: 'appearance-custom-code',
            icon: 'fas fa-code',
            label: app.translator.trans('core.admin.appearance.sections.custom_code.label'),
            description: app.translator.trans('core.admin.appearance.sections.custom_code.description'),
            items: ['custom-header', 'custom-footer', 'custom-css'],
          },
        ]).toArray()}
      </Form>,
      90
    );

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
        {this.buildSettingComponent({
          type: 'switch',
          setting: 'open_as_app',
          label: app.translator.trans('core.admin.appearance.open_as_app_label'),
          help: app.translator.trans('core.admin.appearance.open_as_app_help'),
        })}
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

    items.add(
      'theme-modes',
      this.buildSettingComponent(function () {
        return (
          <div className="Form-group">
            <label>{app.translator.trans('core.admin.appearance.color_scheme_label')}</label>
            <div className="ThemeMode-list">
              {ThemeMode.colorSchemes.map((mode) => (
                <ThemeMode
                  mode={mode.id}
                  label={this.colorSchemeLabel(mode)}
                  onclick={() => {
                    this.setting('color_scheme')(mode.id);

                    app.setColorScheme(mode.id);
                  }}
                  selected={this.setting('color_scheme')() === mode.id}
                />
              ))}
            </div>
          </div>
        );
      }),
      60
    );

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
        57
      );

      items.add('available-color-schemes', this.availableColorSchemes(), 56);
    }

    items.add('submit', <div className="Form-group">{this.submitButton()}</div>, 0);

    return items;
  }

  usersCanChooseColorScheme(): boolean {
    const value: unknown = this.setting('allow_user_color_scheme')();

    return !!value && value !== '0';
  }

  availableColorSchemes(): Mithril.Children {
    return (
      <div className="Form-group" role="group" aria-labelledby="available-color-schemes-label" aria-describedby="available-color-schemes-help">
        <label id="available-color-schemes-label">{app.translator.trans('core.admin.appearance.available_color_schemes.label')}</label>
        <div id="available-color-schemes-help" className="helpText">
          {app.translator.trans('core.admin.appearance.available_color_schemes.help')}
        </div>
        {this.availableColorSchemeItems().toArray()}
      </div>
    );
  }

  availableColorSchemeItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    ThemeMode.colorSchemes.forEach((scheme, index) => {
      const fixed = this.fixedColorSchemeAvailability(scheme.id);

      items.add(
        scheme.id,
        <Switch
          className="AppearancePage-availableColorScheme"
          state={fixed?.available ?? !this.disabledColorSchemes().includes(scheme.id)}
          disabled={!!fixed}
          onchange={(available: boolean) => this.setColorSchemeAvailable(scheme.id, available)}
        >
          {this.colorSchemeLabel(scheme)}
          {fixed && <span className="AppearancePage-availableColorScheme-reason"> — {fixed.reason}</span>}
        </Switch>,
        ThemeMode.colorSchemes.length - index
      );
    });

    return items;
  }

  /**
   * Whether a scheme has to be available, or can't be, because of the other
   * choices on this page, and why. `null` when it is up to the admin. The server applies
   * the same rules in `Flarum\Frontend\ColorSchemes::disabled()`.
   */
  fixedColorSchemeAvailability(scheme: string): { available: boolean; reason: Mithril.Children } | null {
    const forumDefault = this.setting('color_scheme')();
    const followsSystem: string[] = [ColorScheme.Light, ColorScheme.Dark];

    if (scheme === forumDefault) {
      return { available: true, reason: app.translator.trans('core.admin.appearance.available_color_schemes.default_text') };
    }

    if (forumDefault === ColorScheme.Auto && followsSystem.includes(scheme)) {
      return { available: true, reason: app.translator.trans('core.admin.appearance.available_color_schemes.needed_by_default_text') };
    }

    if (scheme === ColorScheme.Auto && followsSystem.some((id) => id !== forumDefault && this.disabledColorSchemes().includes(id))) {
      return { available: false, reason: app.translator.trans('core.admin.appearance.available_color_schemes.needs_light_and_dark_text') };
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

    app.generalIndex.for('core-appearance').add('settings', [
      {
        id: 'colors_heading',
        label: app.translator.trans('core.admin.appearance.colors_heading', {}, true),
        help: app.translator.trans('core.admin.appearance.colors_text', {}, true),
      },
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
        id: 'available_color_schemes',
        label: app.translator.trans('core.admin.appearance.available_color_schemes.label', {}, true),
        help: app.translator.trans('core.admin.appearance.available_color_schemes.help', {}, true),
        visible: () => !!Number(app.data.settings.allow_user_color_scheme),
      },
      {
        id: 'colored_header',
        label: app.translator.trans('core.admin.appearance.colored_header_label', {}, true),
      },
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
