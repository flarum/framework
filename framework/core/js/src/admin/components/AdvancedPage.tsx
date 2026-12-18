import app from '../../admin/app';
import AdminPage from './AdminPage';
import type { IPageAttrs } from '../../common/components/Page';
import type Mithril from 'mithril';
import Form from '../../common/components/Form';
import extractText from '../../common/utils/extractText';
import FormSectionGroup from './FormSectionGroup';
import FormSection from './FormSection';
import ItemList from '../../common/utils/ItemList';
import InfoTile from '../../common/components/InfoTile';
import { MaintenanceMode } from '../../common/Application';
import Button from '../../common/components/Button';
import LoadingIndicator from '../../common/components/LoadingIndicator';
import Switch from '../../common/components/Switch';
import Select from '../../common/components/Select';
import classList from '../../common/utils/classList';
import ExtensionBisect from './ExtensionBisect';
import { DatabaseDriver, type AccessTokenLifetime, type ScheduledTask } from '../AdminApplication';
import { DURATION_UNITS, toDuration, toSeconds, type DurationUnit } from '../../common/utils/duration';
import type { SaveSubmitEvent } from './AdminPage';
import { formatNextRunInTimezone } from '../utils/schedulerSchedule';
import dayjs from 'dayjs';

export default class AdvancedPage<CustomAttrs extends IPageAttrs = IPageAttrs> extends AdminPage<CustomAttrs> {
  searchDriverOptions: Record<string, Record<string, string>> = {};
  urlRequestedModalHasBeenShown = false;
  schedulerLoading = false;
  private schedulerRequestId = 0;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    const locale = this.driverLocale();

    Object.keys(app.data.searchDrivers).forEach((model) => {
      this.searchDriverOptions[model] = {};

      app.data.searchDrivers[model].forEach((option) => {
        this.searchDriverOptions[model][option] = locale.search[option] || option;
      });
    });

    if (!app.data.schedulerTasks) {
      this.refreshSchedulerTasks();
    }
  }

  headerInfo() {
    return {
      className: 'AdvancedPage',
      icon: 'fas fa-cog',
      title: app.translator.trans('core.admin.advanced.title'),
      description: app.translator.trans('core.admin.advanced.description'),
    };
  }

  content() {
    if (m.route.param('modal') === 'extension-bisect' && !this.urlRequestedModalHasBeenShown) {
      this.urlRequestedModalHasBeenShown = true;
      setTimeout(() => app.modal.show(ExtensionBisect), 150);
    }

    return [
      <Form className="AdminPage-settingsForm--sectioned AdvancedPage-container">
        <FormSectionGroup>{this.sectionItems().toArray()}</FormSectionGroup>
        <div className="Form-group Form-controls">{this.submitButton()}</div>
      </Form>,
    ];
  }

  driverLocale(): Record<string, Record<string, string>> {
    return {
      search: {
        default: extractText(app.translator.trans('core.admin.advanced.search.driver_options.default')),
      },
    };
  }

  sectionItems() {
    const items = new ItemList<Mithril.Children>();

    items.add('search', this.searchDrivers(), 100);

    items.add('maintenance', this.maintenance(), 90);

    items.add('fontawesome', this.fontAwesome(), 85);

    if (app.data.dbDriver === DatabaseDriver.PostgreSQL) {
      items.add(DatabaseDriver.PostgreSQL, this.pgsqlSettings(), 80);
    }

    items.add('queue', this.queue(), 70);

    items.add('scheduler', this.scheduler(), 65);

    items.add('sessions', this.sessions(), 60);

    return items;
  }

  saveSettings(e: SaveSubmitEvent) {
    const timezoneChanged = 'scheduler.timezone' in this.dirty();

    return super.saveSettings(e).then(() => {
      if (timezoneChanged) {
        return this.refreshSchedulerTasks();
      }

      return undefined;
    });
  }

  refreshSchedulerTasks() {
    const requestId = ++this.schedulerRequestId;
    this.schedulerLoading = true;

    return app
      .request<{ data: ScheduledTask[]; meta?: { timezones?: string[] } }>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/scheduler',
      })
      .then((response) => {
        if (requestId !== this.schedulerRequestId) return;

        app.data.schedulerTasks = response.data;
        if (response.meta?.timezones) {
          app.data.schedulerTimezones = response.meta.timezones;
        }
      })
      .catch(() => {})
      .finally(() => {
        if (requestId === this.schedulerRequestId) {
          this.schedulerLoading = false;
          m.redraw();
        }
      });
  }

  scheduler() {
    return (
      <FormSection icon="fas fa-clock" label={app.translator.trans('core.admin.advanced.scheduler.section_label')}>
        {this.schedulerItems().toArray()}
      </FormSection>
    );
  }

  schedulerItems() {
    const items = new ItemList<Mithril.Children>();
    const currentTimezone = app.data.settings['scheduler.timezone'] || 'UTC';
    const timezones = app.data.schedulerTimezones?.length ? app.data.schedulerTimezones : Array.from(new Set(['UTC', currentTimezone]));
    const timezoneOptions = Object.fromEntries(timezones.map((tz) => [tz, tz]));

    items.add(
      'timezone',
      <Form>
        {this.buildSettingComponent({
          type: 'select',
          setting: 'scheduler.timezone',
          options: timezoneOptions,
          default: 'UTC',
          label: app.translator.trans('core.admin.advanced.scheduler.timezone_label'),
          help: app.translator.trans('core.admin.advanced.scheduler.timezone_help'),
        })}
      </Form>,
      100
    );

    items.add('tasks', this.schedulerTasksList(), 90);

    return items;
  }

  schedulerTasksList() {
    const tasks = app.data.schedulerTasks;

    return (
      <div className="Form-group SchedulerTasks">
        <label>{app.translator.trans('core.admin.advanced.scheduler.tasks_label')}</label>
        <p className="helpText">{app.translator.trans('core.admin.advanced.scheduler.tasks_help')}</p>
        {this.schedulerLoading && !tasks ? (
          <LoadingIndicator />
        ) : !tasks || tasks.length === 0 ? (
          <InfoTile icon="fas fa-clock" className="InfoTile--muted">
            {app.translator.trans('core.admin.advanced.scheduler.no_tasks')}
          </InfoTile>
        ) : (
          <ul className="SchedulerTasks-list">{tasks.map((task) => this.schedulerTaskItem(task))}</ul>
        )}
      </div>
    );
  }

  schedulerTaskItem(task: ScheduledTask) {
    const extensionTitle = task.extension
      ? app.data.extensions[task.extension]?.extra['flarum-extension']?.title || task.extension
      : app.translator.trans('core.admin.advanced.scheduler.core_source');

    const commandLabel = task.args.length ? `${task.command} ${task.args.join(' ')}` : task.command;
    const nextRunFormatted = formatNextRunInTimezone(task.nextRunAt, task.timezone);
    const nextRunRelative = task.nextRunAt ? dayjs(task.nextRunAt).fromNow() : null;

    return (
      <li
        className={classList('SchedulerTask', { 'SchedulerTask--overridden': task.overridden, 'SchedulerTask--locked': !task.overridable })}
        key={task.id}
      >
        <div className="SchedulerTask-main">
          <div className="SchedulerTask-header">
            <code className="SchedulerTask-command">{commandLabel}</code>
            <span className="SchedulerTask-badge">{extensionTitle}</span>
            {task.overridden && (
              <span className="SchedulerTask-badge SchedulerTask-badge--overridden">
                {app.translator.trans('core.admin.advanced.scheduler.overridden_badge')}
              </span>
            )}
            {!task.overridable && (
              <span
                className="SchedulerTask-badge SchedulerTask-badge--locked"
                title={extractText(app.translator.trans('core.admin.advanced.scheduler.locked_help'))}
              >
                <i className="fas fa-lock" aria-hidden="true" /> {app.translator.trans('core.admin.advanced.scheduler.locked_badge')}
              </span>
            )}
          </div>
          {task.description && <p className="helpText SchedulerTask-description">{task.description}</p>}
          <div className="helpText SchedulerTask-meta">
            <span className="SchedulerTask-schedule">
              <code>{task.expression}</code> · {task.timezone}
            </span>
            {task.overridden && task.expression !== task.defaultExpression && (
              <span className="SchedulerTask-default">
                {app.translator.trans('core.admin.advanced.scheduler.default_schedule_label', { expression: task.defaultExpression })}
              </span>
            )}
            <span className="SchedulerTask-nextRun">
              {app.translator.trans('core.admin.advanced.scheduler.next_run_label', {
                time: nextRunRelative ? `${nextRunFormatted} (${nextRunRelative})` : nextRunFormatted,
              })}
            </span>
          </div>
        </div>
        {task.overridable && (
          <div className="SchedulerTask-actions">
            <Button
              className="Button Button--icon SchedulerTask-edit"
              icon="fas fa-pencil-alt"
              aria-label={extractText(app.translator.trans('core.admin.advanced.scheduler.edit_button'))}
              onclick={() =>
                app.modal.show(() => import('./EditScheduledTaskModal'), {
                  task,
                  onsave: () => m.redraw(),
                })
              }
            />
          </div>
        )}
      </li>
    );
  }

  sessions() {
    return (
      <FormSection icon="fas fa-user-clock" label={app.translator.trans('core.admin.advanced.sessions.section_label')}>
        {this.sessionItems().toArray()}
      </FormSection>
    );
  }

  sessionItems() {
    const items = new ItemList<Mithril.Children>();

    // Pinned in config.php, so an administrator can be shown what the lengths
    // are without being able to loosen them from here.
    if (app.data.sessionByConfig) {
      items.add('content', this.sessionConfigOverride(), 100);

      return items;
    }

    items.add('lifetime', this.sessionLifetime(), 100);

    const tokens = this.sessionTokenLifetimes();
    if (tokens) items.add('tokens', tokens, 90);

    items.add('cookie', this.sessionCookieControl(), 80);

    return items;
  }

  sessionConfigOverride() {
    const tokens = app.data.accessTokenLifetimes || [];

    return (
      <div className="Form-group">
        <label>{app.translator.trans('core.admin.advanced.sessions.config_override.label')}</label>
        <p className="helpText">{app.translator.trans('core.admin.advanced.sessions.config_override.help')}</p>
        <ul className="SessionLifetimes-summary">
          <li>
            <strong>{app.translator.trans('core.admin.advanced.sessions.lifetime_label')}</strong>{' '}
            {this.durationLabel((app.data.sessionLifetime || 0) * 60)}
          </li>
          {tokens.map((token) => (
            <li key={token.type}>
              <strong>{this.tokenTypeLabel(token.type)}</strong> {this.durationLabel(token.lifetime)}
            </li>
          ))}
          <li>
            <strong>{app.translator.trans('core.admin.advanced.sessions.cookie_expires_on_close_label')}</strong>{' '}
            {app.translator.trans(`core.admin.advanced.sessions.${app.data.sessionCookieExpiresOnClose ? 'enabled' : 'disabled'}`)}
          </li>
        </ul>
      </div>
    );
  }

  sessionLifetime() {
    return (
      <Form>
        {this.buildSettingComponent({
          type: 'number',
          setting: 'session.lifetime',
          label: app.translator.trans('core.admin.advanced.sessions.lifetime_label'),
          help: app.translator.trans('core.admin.advanced.sessions.lifetime_help'),
          placeholder: '120',
          min: 1,
        })}
      </Form>
    );
  }

  /**
   * One control per registered token type, so a type added by an extension is
   * configured here alongside the ones core ships.
   */
  sessionTokenLifetimes() {
    const tokens = app.data.accessTokenLifetimes || [];

    if (!tokens.length) return null;

    return <Form>{tokens.map((token) => this.tokenLifetimeControl(token))}</Form>;
  }

  tokenLifetimeControl(token: AccessTokenLifetime) {
    const setting = this.setting(`session.tokens.${token.type}`, String(token.lifetime));
    const current = toDuration(Number(setting()) || token.lifetime);

    const update = (value: number, unit: DurationUnit) => setting(String(toSeconds(value, unit)));

    return (
      <div className="Form-group SessionLifetime" key={token.type}>
        <label>{this.tokenTypeLabel(token.type)}</label>
        <p className="helpText">{this.tokenTypeHelp(token.type)}</p>
        <div className="SessionLifetime-input">
          <input
            className="FormControl SessionLifetime-value"
            type="number"
            min="0"
            value={current.value}
            aria-label={app.translator.trans('core.admin.advanced.sessions.duration_value_label')}
            oninput={(e: InputEvent) => update(Number((e.target as HTMLInputElement).value), current.unit)}
          />
          <Select
            wrapperAttrs={{ className: 'SessionLifetime-unit' }}
            value={current.unit}
            aria-label={app.translator.trans('core.admin.advanced.sessions.duration_unit_label')}
            options={Object.fromEntries(
              DURATION_UNITS.map(({ unit }) => [unit, extractText(app.translator.trans(`core.admin.advanced.sessions.units.${unit}`))])
            )}
            onchange={(unit: DurationUnit) => update(current.value, unit)}
          />
        </div>
      </div>
    );
  }

  sessionCookieControl() {
    return (
      <Form>
        {this.buildSettingComponent({
          type: 'switch',
          setting: 'session.cookie_expires_on_close',
          label: app.translator.trans('core.admin.advanced.sessions.cookie_expires_on_close_label'),
          help: app.translator.trans('core.admin.advanced.sessions.cookie_expires_on_close_help'),
        })}
      </Form>
    );
  }

  /**
   * A name for a token type. Types core knows about are named properly; one
   * added by an extension falls back to its own identifier rather than going
   * unlabelled.
   */
  tokenTypeLabel(type: string): string {
    const key = `core.admin.advanced.sessions.token_types.${type}.label`;
    const translated = extractText(app.translator.trans(key));

    return translated === key ? type : translated;
  }

  tokenTypeHelp(type: string): Mithril.Children {
    const key = `core.admin.advanced.sessions.token_types.${type}.help`;
    const translated = extractText(app.translator.trans(key));

    return translated === key ? null : translated;
  }

  durationLabel(seconds: number): string {
    const { value, unit } = toDuration(seconds);

    if (!seconds) return extractText(app.translator.trans('core.admin.advanced.sessions.never_expires'));

    return `${value} ${extractText(app.translator.trans(`core.admin.advanced.sessions.units.${unit}`))}`;
  }

  searchDrivers() {
    const hasOtherDrivers = Object.keys(this.searchDriverOptions).some((model) => Object.keys(this.searchDriverOptions[model]).length > 1);

    const cjkCapableDriver = app.data.dbDriver === DatabaseDriver.MySQL || app.data.dbDriver === DatabaseDriver.MariaDB;

    return (
      <FormSection icon="fas fa-search" label={app.translator.trans('core.admin.advanced.search.section_label')}>
        {hasOtherDrivers ? (
          <Form>
            {Object.keys(this.searchDriverOptions).map((model) => {
              const options = this.searchDriverOptions[model];
              const modelLocale = AdminPage.modelLocale()[model] || model;

              if (Object.keys(options).length > 1) {
                return this.buildSettingComponent({
                  type: 'select',
                  setting: `search_driver_${model}`,
                  options,
                  label: app.translator.trans('core.admin.advanced.search.driver_heading', { model: modelLocale }),
                  help: app.translator.trans('core.admin.advanced.search.driver_text', { model: modelLocale }),
                });
              }

              return null;
            })}
          </Form>
        ) : (
          <InfoTile icon="fas fa-database" className="InfoTile--warning">
            {app.translator.trans('core.admin.advanced.search.no_other_drivers')}
          </InfoTile>
        )}
        <Form>
          {this.buildSettingComponent({
            type: 'number',
            setting: 'search_min_length',
            label: app.translator.trans('core.admin.advanced.search.min_length_label'),
            help: app.translator.trans('core.admin.advanced.search.min_length_help'),
            placeholder: '3',
            min: 1,
          })}
        </Form>
        {cjkCapableDriver && (
          <Form>
            {this.buildSettingComponent({
              type: 'switch',
              setting: 'search_cjk_mode',
              label: app.translator.trans('core.admin.advanced.search.cjk_mode_label'),
              help: app.translator.trans('core.admin.advanced.search.cjk_mode_help'),
            })}
          </Form>
        )}
      </FormSection>
    );
  }

  maintenance() {
    return (
      <FormSection icon="fas fa-tools" label={app.translator.trans('core.admin.advanced.maintenance.section_label')}>
        <Form>
          {this.buildSettingComponent({
            type: 'select',
            help: app.translator.trans('core.admin.advanced.maintenance.help'),
            setting: 'maintenance_mode',
            refreshAfterSaving: true,
            disabled: app.data.bisecting,
            options: {
              [MaintenanceMode.NO_MAINTENANCE]: app.translator.trans('core.admin.advanced.maintenance.options.' + MaintenanceMode.NO_MAINTENANCE),
              [MaintenanceMode.HIGH_MAINTENANCE]: {
                label: app.translator.trans('core.admin.advanced.maintenance.options.' + MaintenanceMode.HIGH_MAINTENANCE),
                disabled: true,
              },
              [MaintenanceMode.LOW_MAINTENANCE]: app.translator.trans('core.admin.advanced.maintenance.options.' + MaintenanceMode.LOW_MAINTENANCE),
              [MaintenanceMode.SAFE_MODE]: app.translator.trans('core.admin.advanced.maintenance.options.' + MaintenanceMode.SAFE_MODE),
            },
            default: MaintenanceMode.NO_MAINTENANCE,
          })}
          {this.setting('maintenance_mode')() === MaintenanceMode.SAFE_MODE
            ? this.buildSettingComponent({
                type: 'dropdown',
                label: app.translator.trans('core.admin.advanced.maintenance.safe_mode_extensions'),
                help: app.data.safeModeExtensionsConfig
                  ? app.translator.trans('core.admin.advanced.maintenance.safe_mode_extensions_override_help', {
                      extensions: app.data.safeModeExtensionsConfig.map((id) => app.data.extensions[id].extra['flarum-extension'].title).join(', '),
                    })
                  : null,
                setting: 'safe_mode_extensions',
                json: true,
                refreshAfterSaving: true,
                multiple: true,
                disabled: app.data.safeModeExtensionsConfig,
                options: Object.entries(app.data.extensions).reduce((acc, [id, extension]) => {
                  const requiredExtensions = extension.require
                    ? Object.entries(app.data.extensions).filter(([, e]) => extension.require![e.name])
                    : [];

                  // @ts-ignore
                  acc[id] = {
                    label: extension.extra['flarum-extension'].title,
                    disabled: (value: string[]) => {
                      let dependenciesMet = true;

                      if (extension.require) {
                        dependenciesMet = !requiredExtensions.length || requiredExtensions.every(([id]) => value.includes(id));
                      }

                      return !dependenciesMet;
                    },
                    tooltip: requiredExtensions.length
                      ? `Requires: ${requiredExtensions.map(([, e]) => e.extra['flarum-extension'].title).join(', ')}`
                      : undefined,
                  };
                  return acc;
                }, {}),
              })
            : null}
          {app.data.maintenanceByConfig ? (
            <div className="Form-group">
              <label>{app.translator.trans('core.admin.advanced.maintenance.config_override.label')}</label>
              <p className="helpText">{app.translator.trans('core.admin.advanced.maintenance.config_override.help')}</p>
              <strong className="helpText">{app.translator.trans('core.admin.advanced.maintenance.options.' + app.data.maintenanceMode)}</strong>
            </div>
          ) : null}
          <div className="Form-group">
            <label>{app.translator.trans('core.admin.advanced.maintenance.bisect.label')}</label>
            <p className="helpText">{app.translator.trans('core.admin.advanced.maintenance.bisect.help')}</p>
            <Button
              className={classList('Button', { 'Button--warning': app.data.bisecting })}
              onclick={() => app.modal.show(ExtensionBisect)}
              disabled={app.data.maintenanceMode && app.data.maintenanceMode !== MaintenanceMode.LOW_MAINTENANCE}
              icon="fas fa-bug"
            >
              {app.translator.trans('core.admin.advanced.maintenance.bisect.' + (app.data.bisecting ? 'continue_button_text' : 'begin_button_text'))}
            </Button>
          </div>
        </Form>
      </FormSection>
    );
  }

  queue() {
    return (
      <FormSection icon="fas fa-layer-group" label={app.translator.trans('core.admin.advanced.queue.section_label')}>
        {this.queueItems().toArray()}
      </FormSection>
    );
  }

  queueItems() {
    const items = new ItemList<Mithril.Children>();
    const driver = app.data.queueDriver || 'sync';

    // Extensions can remove this and add their own by key
    if (driver === 'sync') {
      items.add('content', this.queueSyncContent(), 100);
    } else if (driver === 'database') {
      items.add('content', this.queueDatabaseContent(), 100);
    } else {
      items.add('content', this.queueCustomContent(), 100);
    }

    if (driver !== 'sync') {
      items.add('pause', this.queuePauseControl(), 110);
    }

    return items;
  }

  queuePauseControl() {
    const paused = app.data.pausedQueues || [];
    const knownQueues = app.data.knownQueues || ['default'];
    const allPaused = paused.includes('*');

    const toggle = (queue: string, value: boolean) =>
      app
        .request({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/queue/pause',
          body: { paused: value, queue },
        })
        .then(() => {
          app.data.pausedQueues = value ? [...paused, queue] : paused.filter((name) => name !== queue);
          m.redraw();
        });

    // With a single known queue, separate "all" and per-queue switches are
    // redundant — offer one switch that pauses everything.
    if (knownQueues.length <= 1) {
      return (
        <div className="Form-group AdvancedPage-queuePause">
          <Switch state={allPaused || paused.includes(knownQueues[0])} onchange={(value: boolean) => toggle('*', value)}>
            {app.translator.trans('core.admin.advanced.queue.pause_label')}
          </Switch>
          <p className="helpText">{app.translator.trans('core.admin.advanced.queue.pause_help')}</p>
        </div>
      );
    }

    return (
      <div className="Form-group AdvancedPage-queuePause">
        <Switch state={allPaused} onchange={(value: boolean) => toggle('*', value)}>
          {app.translator.trans('core.admin.advanced.queue.pause_all_label')}
        </Switch>
        {knownQueues.map((queue) => (
          <Switch state={allPaused || paused.includes(queue)} disabled={allPaused} onchange={(value: boolean) => toggle(queue, value)}>
            {app.translator.trans('core.admin.advanced.queue.pause_queue_label', { queue })}
          </Switch>
        ))}
        <p className="helpText">{app.translator.trans('core.admin.advanced.queue.pause_help')}</p>
      </div>
    );
  }

  queueSyncContent() {
    return (
      <InfoTile icon="fas fa-bolt" className="InfoTile--muted">
        <p>{app.translator.trans('core.admin.advanced.queue.sync_info')}</p>
        <p className="helpText">{app.translator.trans('core.admin.advanced.queue.sync_help')}</p>
      </InfoTile>
    );
  }

  queueDatabaseContent() {
    return <Form>{this.queueDatabaseSettings().toArray()}</Form>;
  }

  queueDatabaseSettings() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'retries',
      this.buildSettingComponent({
        type: 'number',
        setting: 'database-queue.retries',
        label: app.translator.trans('core.admin.advanced.queue.retries_label'),
        help: app.translator.trans('core.admin.advanced.queue.retries_help'),
        placeholder: '1',
        min: 1,
      }),
      100
    );

    items.add(
      'memory',
      this.buildSettingComponent({
        type: 'number',
        setting: 'database-queue.memory',
        label: app.translator.trans('core.admin.advanced.queue.memory_label'),
        help: app.translator.trans('core.admin.advanced.queue.memory_help'),
        placeholder: '128',
        min: 32,
      }),
      90
    );

    items.add(
      'timeout',
      this.buildSettingComponent({
        type: 'number',
        setting: 'database-queue.timeout',
        label: app.translator.trans('core.admin.advanced.queue.timeout_label'),
        help: app.translator.trans('core.admin.advanced.queue.timeout_help'),
        placeholder: '60',
        min: 1,
      }),
      80
    );

    items.add(
      'rest',
      this.buildSettingComponent({
        type: 'number',
        setting: 'database-queue.rest',
        label: app.translator.trans('core.admin.advanced.queue.rest_label'),
        help: app.translator.trans('core.admin.advanced.queue.rest_help'),
        placeholder: '0',
        min: 0,
      }),
      70
    );

    items.add(
      'backoff',
      this.buildSettingComponent({
        type: 'number',
        setting: 'database-queue.backoff',
        label: app.translator.trans('core.admin.advanced.queue.backoff_label'),
        help: app.translator.trans('core.admin.advanced.queue.backoff_help'),
        placeholder: '0',
        min: 0,
      }),
      60
    );

    return items;
  }

  queueCustomContent() {
    const driver = app.data.queueDriver;
    return <InfoTile icon="fas fa-server">{app.translator.trans('core.admin.advanced.queue.custom_driver', { driver })}</InfoTile>;
  }

  pgsqlSettings() {
    return (
      <FormSection icon="fas fa-database" label={DatabaseDriver.PostgreSQL}>
        <Form>
          {this.buildSettingComponent({
            type: 'select',
            setting: 'pgsql_search_configuration',
            options: app.data.dbOptions.search_configurations,
            label: app.translator.trans('core.admin.advanced.pgsql.search_configuration'),
          })}
        </Form>
      </FormSection>
    );
  }

  fontAwesome() {
    const source = this.setting('fontawesome_source')() || 'local';

    // Use config values if config override is active, otherwise use database settings
    const configSource = app.data.fontawesomeConfig?.source || source;
    const configCdnUrl = app.data.fontawesomeConfig?.cdn_url || this.setting('fontawesome_cdn_url')();
    const configKitUrl = app.data.fontawesomeConfig?.kit_url || this.setting('fontawesome_kit_url')();

    return (
      <FormSection icon="fas fa-icons" label={app.translator.trans('core.admin.advanced.fontawesome.section_label')}>
        {app.data.fontawesomeByConfig ? (
          <div className="Form-group">
            <label>{app.translator.trans('core.admin.advanced.fontawesome.config_override.label')}</label>
            <p className="helpText">{app.translator.trans('core.admin.advanced.fontawesome.config_override.help')}</p>
            <strong className="helpText">
              {app.translator.trans('core.admin.advanced.fontawesome.source_' + configSource)}
              {configSource === 'cdn' && configCdnUrl && <span>: {configCdnUrl}</span>}
              {configSource === 'kit' && configKitUrl && <span>: {configKitUrl}</span>}
            </strong>
          </div>
        ) : (
          <Form>
            {this.buildSettingComponent({
              type: 'select',
              setting: 'fontawesome_source',
              label: app.translator.trans('core.admin.advanced.fontawesome.source_label'),
              help: app.translator.trans('core.admin.advanced.fontawesome.source_help'),
              options: {
                local: app.translator.trans('core.admin.advanced.fontawesome.source_local'),
                cdn: app.translator.trans('core.admin.advanced.fontawesome.source_cdn'),
                kit: app.translator.trans('core.admin.advanced.fontawesome.source_kit'),
              },
              default: 'local',
            })}

            {source === 'cdn' &&
              this.buildSettingComponent({
                type: 'text',
                setting: 'fontawesome_cdn_url',
                label: app.translator.trans('core.admin.advanced.fontawesome.cdn_url_label'),
                help: app.translator.trans('core.admin.advanced.fontawesome.cdn_url_help'),
                placeholder: 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/7.2.0/css/all.min.css',
              })}

            {source === 'kit' &&
              this.buildSettingComponent({
                type: 'text',
                setting: 'fontawesome_kit_url',
                label: app.translator.trans('core.admin.advanced.fontawesome.kit_url_label'),
                help: app.translator.trans('core.admin.advanced.fontawesome.kit_url_help'),
                placeholder: 'https://kit.fontawesome.com/YOUR_KIT_CODE.js',
              })}
          </Form>
        )}

        <Form>
          {this.buildSettingComponent({
            type: 'text',
            setting: 'fontawesome_forced_style',
            label: app.translator.trans('core.admin.advanced.fontawesome.forced_style_label'),
            help: app.translator.trans('core.admin.advanced.fontawesome.forced_style_help'),
            placeholder: 'fa-light',
          })}
        </Form>

        <Button className="Button" icon="fas fa-icons" onclick={() => app.modal.show(() => import('./FontAwesomePreviewModal'))}>
          {app.translator.trans('core.admin.advanced.fontawesome.preview.button')}
        </Button>
      </FormSection>
    );
  }

  static register() {
    app.generalIndex.group('core-advanced', {
      label: app.translator.trans('core.admin.advanced.title', {}, true),
      icon: {
        name: 'fas fa-cog',
      },
      link: app.route('advanced'),
    });

    app.generalIndex.for('core-advanced').add('settings', [
      {
        id: 'search_min_length',
        label: app.translator.trans('core.admin.advanced.search.min_length_label', {}, true),
        help: app.translator.trans('core.admin.advanced.search.min_length_help', {}, true),
      },
      {
        id: 'maintenance_mode',
        label: app.translator.trans('core.admin.advanced.maintenance.section_label', {}, true),
        help: app.translator.trans('core.admin.advanced.maintenance.help', {}, true),
      },
      {
        id: 'safe_mode_extensions',
        label: app.translator.trans('core.admin.advanced.maintenance.safe_mode_extensions', {}, true),
        visible: () => app.data.maintenanceMode === MaintenanceMode.SAFE_MODE,
      },
      {
        id: 'extension_bisect',
        label: app.translator.trans('core.admin.advanced.maintenance.bisect.label', {}, true),
        help: app.translator.trans('core.admin.advanced.maintenance.bisect.help', {}, true),
      },
      {
        id: 'database-queue.retries',
        label: app.translator.trans('core.admin.advanced.queue.retries_label', {}, true),
        help: app.translator.trans('core.admin.advanced.queue.retries_help', {}, true),
        visible: () => (app.data.queueDriver || 'sync') === 'database',
      },
      {
        id: 'database-queue.memory',
        label: app.translator.trans('core.admin.advanced.queue.memory_label', {}, true),
        help: app.translator.trans('core.admin.advanced.queue.memory_help', {}, true),
        visible: () => (app.data.queueDriver || 'sync') === 'database',
      },
      {
        id: 'database-queue.timeout',
        label: app.translator.trans('core.admin.advanced.queue.timeout_label', {}, true),
        help: app.translator.trans('core.admin.advanced.queue.timeout_help', {}, true),
        visible: () => (app.data.queueDriver || 'sync') === 'database',
      },
      {
        id: 'database-queue.rest',
        label: app.translator.trans('core.admin.advanced.queue.rest_label', {}, true),
        help: app.translator.trans('core.admin.advanced.queue.rest_help', {}, true),
        visible: () => (app.data.queueDriver || 'sync') === 'database',
      },
      {
        id: 'database-queue.backoff',
        label: app.translator.trans('core.admin.advanced.queue.backoff_label', {}, true),
        help: app.translator.trans('core.admin.advanced.queue.backoff_help', {}, true),
        visible: () => (app.data.queueDriver || 'sync') === 'database',
      },
      {
        id: 'fontawesome_source',
        label: app.translator.trans('core.admin.advanced.fontawesome.source_label', {}, true),
        help: app.translator.trans('core.admin.advanced.fontawesome.source_help', {}, true),
      },
      {
        id: 'fontawesome_cdn_url',
        label: app.translator.trans('core.admin.advanced.fontawesome.cdn_url_label', {}, true),
        visible: () => app.data.settings.fontawesome_source === 'cdn' && !app.data.fontawesomeByConfig,
      },
      {
        id: 'fontawesome_kit_url',
        label: app.translator.trans('core.admin.advanced.fontawesome.kit_url_label', {}, true),
        visible: () => app.data.settings.fontawesome_source === 'kit' && !app.data.fontawesomeByConfig,
      },
      {
        id: 'scheduler.timezone',
        label: app.translator.trans('core.admin.advanced.scheduler.timezone_label', {}, true),
        help: app.translator.trans('core.admin.advanced.scheduler.timezone_help', {}, true),
      },
    ]);
  }
}
