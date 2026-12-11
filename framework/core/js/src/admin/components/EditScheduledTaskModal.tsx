import app from '../../admin/app';
import FormModal, { IFormModalAttrs } from '../../common/components/FormModal';
import Button from '../../common/components/Button';
import Form from '../../common/components/Form';
import Select from '../../common/components/Select';
import Stream from '../../common/utils/Stream';
import extractText from '../../common/utils/extractText';
import type Mithril from 'mithril';
import type { ScheduledTask } from '../AdminApplication';

export interface IEditScheduledTaskModalAttrs extends IFormModalAttrs {
  task: ScheduledTask;
  onsave?: (tasks: ScheduledTask[]) => void;
}

/**
 * Allows administrators to override a scheduled task's 5-field cron expression
 * and timezone, or reset it back to the extension's default schedule.
 */
export default class EditScheduledTaskModal<
  CustomAttrs extends IEditScheduledTaskModalAttrs = IEditScheduledTaskModalAttrs,
> extends FormModal<CustomAttrs> {
  task!: ScheduledTask;
  expression!: Stream<string>;
  timezone!: Stream<string>;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.task = this.attrs.task;
    this.expression = Stream(this.task.expression);

    // Empty string represents inheriting the global/extension default timezone.
    const defaultEffectiveTimezone = this.task.defaultTimezone || app.data.settings['scheduler.timezone'] || 'UTC';
    const hasExplicitOverride = this.task.overridden && this.task.timezone !== defaultEffectiveTimezone;
    this.timezone = Stream(hasExplicitOverride ? this.task.timezone : '');
  }

  className() {
    return 'EditScheduledTaskModal Modal--small';
  }

  title() {
    return app.translator.trans('core.admin.advanced.scheduler.edit_modal.title', {
      command: this.task.command,
    });
  }

  content() {
    const defaultTimezone = this.task.defaultTimezone || app.data.settings['scheduler.timezone'] || 'UTC';
    const timezones = app.data.schedulerTimezones?.length ? app.data.schedulerTimezones : ['UTC'];
    const timezoneOptions: Record<string, string> = {
      '': extractText(
        app.translator.trans('core.admin.advanced.scheduler.edit_modal.timezone_default_option', {
          timezone: defaultTimezone,
        })
      ),
      ...Object.fromEntries(timezones.map((tz) => [tz, tz])),
    };

    return (
      <div className="Modal-body">
        <Form>
          <div className="Form-group">
            <label>{app.translator.trans('core.admin.advanced.scheduler.edit_modal.expression_label')}</label>
            <input
              className="FormControl EditScheduledTaskModal-expression"
              name="expression"
              placeholder={this.task.defaultExpression}
              required
              value={this.expression()}
              oninput={(e: InputEvent) => this.expression((e.target as HTMLInputElement).value)}
            />
            <p className="helpText">{app.translator.trans('core.admin.advanced.scheduler.edit_modal.expression_help')}</p>
          </div>

          <div className="Form-group">
            <label>{app.translator.trans('core.admin.advanced.scheduler.edit_modal.timezone_label')}</label>
            <Select value={this.timezone()} options={timezoneOptions} onchange={this.timezone} />
            <p className="helpText">{app.translator.trans('core.admin.advanced.scheduler.edit_modal.timezone_help')}</p>
          </div>

          <div className="Form-group Form-controls">
            <Button type="submit" className="Button Button--primary EditScheduledTaskModal-save" loading={this.loading}>
              {app.translator.trans('core.admin.advanced.scheduler.edit_modal.submit_button')}
            </Button>

            {this.task.overridden && (
              <Button type="button" className="Button EditScheduledTaskModal-reset" disabled={this.loading} onclick={this.resetTask.bind(this)}>
                {app.translator.trans('core.admin.advanced.scheduler.edit_modal.reset_button')}
              </Button>
            )}
          </div>
        </Form>
      </div>
    );
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    this.submitOverride({
      id: this.task.id,
      expression: this.expression().trim(),
      timezone: this.timezone() || null,
    });
  }

  resetTask() {
    this.submitOverride({
      id: this.task.id,
      reset: true,
    });
  }

  protected submitOverride(body: Record<string, unknown>) {
    this.loading = true;
    this.alertAttrs = null;

    app
      .request<{ data: ScheduledTask[] }>({
        method: 'PATCH',
        url: app.forum.attribute('apiUrl') + '/scheduler/tasks',
        body,
        errorHandler: this.onerror.bind(this),
      })
      .then((response) => {
        app.data.schedulerTasks = response.data;
        this.attrs.onsave?.(response.data);
        this.hide();
      })
      .catch(() => {
        this.loading = false;
        m.redraw();
      });
  }
}
