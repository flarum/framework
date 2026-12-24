import app from '../../app';
import Button from '../../../common/components/Button';
import FormModal, { type IFormModalAttrs } from '../../../common/components/FormModal';
import type Model from '../../../common/Model';
import ItemList from '../../../common/utils/ItemList';
import { actionConfirmation } from '../../../common/resource/runAction';
import type ResourceDefinition from '../../../common/resource/ResourceDefinition';
import type Mithril from 'mithril';

export interface ResourceDeleteModalAttrs<M extends Model = Model> extends IFormModalAttrs {
  definition: ResourceDefinition<M>;
  model: M;
  /** Called with the deleted record before the modal closes. */
  ondeleted?: (model: M) => void;
}

/**
 * Confirm and delete one record through the type's `Delete` endpoint (an extension's replacement,
 * such as gdpr's, included). Focus starts on Cancel, the safe choice; errors show as the modal's
 * alert.
 */
export default class ResourceDeleteModal<
  M extends Model = Model,
  Attrs extends ResourceDeleteModalAttrs<M> = ResourceDeleteModalAttrs<M>,
> extends FormModal<Attrs> {
  className(): string {
    return `ResourceDeleteModal ResourceDeleteModal--${this.attrs.definition.type} Modal--small`;
  }

  title(): Mithril.Children {
    return app.translator.trans('core.admin.resource.delete.confirmation_title');
  }

  content(): Mithril.Children {
    return [
      <div className="Modal-body">{this.bodyItems().toArray()}</div>,
      <div className="Modal-footer">
        <div className="ButtonGroup">{this.footerItems().toArray()}</div>
      </div>,
    ];
  }

  /**
   * `confirmation`, naming the record, and `consequence`, the `delete` action's `confirm` text, the
   * generic one without it.
   */
  bodyItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'confirmation',
      <p className="ResourceDeleteModal-confirmation">
        {app.translator.trans('core.admin.resource.delete.confirmation', {
          name: <strong>{this.attrs.definition.recordLabel(this.attrs.model)}</strong>,
        })}
      </p>,
      100
    );

    items.add('consequence', <p className="ResourceDeleteModal-consequence">{this.consequence()}</p>, 90);

    return items;
  }

  consequence(): Mithril.Children {
    const actions = this.attrs.definition.resourceActions();
    const action = actions.has('delete') ? actions.get('delete') : null;

    if (action?.confirm != null) return actionConfirmation(action, 1);

    return app.translator.trans('core.lib.resource.bulk.delete_confirmation');
  }

  /** `cancel` and `submit`. */
  footerItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'cancel',
      <Button className="Button ResourceDeleteModal-cancel" onclick={() => this.hide()} disabled={this.loading}>
        {app.translator.trans('core.admin.resource.delete.cancel_button')}
      </Button>,
      100
    );

    items.add(
      'submit',
      <Button type="submit" className={this.submitClassName()} loading={this.loading}>
        {this.submitLabel()}
      </Button>,
      90
    );

    return items;
  }

  submitLabel(): Mithril.Children {
    return app.translator.trans('core.admin.resource.delete.submit_button');
  }

  submitClassName(): string {
    return 'Button Button--danger ResourceDeleteModal-submit';
  }

  onready(): void {
    this.element.querySelector<HTMLElement>('.ResourceDeleteModal-cancel')?.focus();
  }

  onsubmit(e: SubmitEvent): void {
    e.preventDefault();

    if (this.loading) return;

    this.loading = true;
    this.alertAttrs = null;

    const model = this.attrs.model;

    model
      .delete({}, { errorHandler: this.onerror.bind(this) })
      .then(
        () => {
          this.attrs.ondeleted?.(model);
          this.hide();
        },
        () => {}
      )
      .finally(() => this.loaded());
  }
}
