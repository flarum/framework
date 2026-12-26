import app from '../../app';
import Button from '../../../common/components/Button';
import Form from '../../../common/components/Form';
import FormModal, { type IFormModalAttrs } from '../../../common/components/FormModal';
import LoadingIndicator from '../../../common/components/LoadingIndicator';
import type Model from '../../../common/Model';
import ItemList from '../../../common/utils/ItemList';
import RequestError from '../../../common/utils/RequestError';
import classList from '../../../common/utils/classList';
import type InputFactory from '../../../common/resource/inputs/InputFactory';
import type ResourceDefinition from '../../../common/resource/ResourceDefinition';
import { focusFirstControl, focusFirstInvalidField, groupFormItems, renderFieldError, renderFormField } from '../../../common/resource/ResourceForm';
import ResourceFormState from '../../../common/resource/ResourceFormState';
import type { Field, SaveData } from '../../../common/resource/types';
import { ValidationError } from '../../../common/resource/validation';
import type Mithril from 'mithril';

export interface ResourceFormModalAttrs<M extends Model = Model> extends IFormModalAttrs {
  definition: ResourceDefinition<M>;
  /** The record to edit; omit or null to create one. */
  model?: M | null;
  /** Called with the saved record before the modal closes. */
  onsaved?: (model: M) => void;
}

/** Create or edit one record in a modal, with the fields of its definition. Only changed fields are sent. */
export default class ResourceFormModal<
  M extends Model = Model,
  Attrs extends ResourceFormModalAttrs<M> = ResourceFormModalAttrs<M>,
> extends FormModal<Attrs> {
  /** Null until the definition is loaded. */
  formState: ResourceFormState<M> | null = null;

  loadError: boolean = false;

  /** Set together with `formState`. */
  inputs!: InputFactory;

  protected focused: boolean = false;

  oninit(vnode: Mithril.Vnode<Attrs, this>) {
    super.oninit(vnode);

    ResourceFormState.create<M>(this.attrs.definition, this.attrs.model ?? null).then(
      (state) => {
        this.inputs = this.attrs.definition.formInputs();
        this.formState = state;
        m.redraw();
      },
      (error) => {
        console.error(`ResourceFormModal(${this.attrs.definition.type}):`, error);
        this.loadError = true;
        m.redraw();
      }
    );
  }

  onupdate(vnode: Mithril.VnodeDOM<Attrs, this>) {
    super.onupdate(vnode);

    // The fields can render after `onready()`, which then has nothing to focus.
    if (this.formState && !this.focused) {
      this.focused = true;
      this.focusFirstField();
    }
  }

  /** Focuses by the form's own rule, not the first input of the modal. */
  onready(): void {
    this.focusFirstField();
  }

  /** Selects the field's text only when this call gives it the focus: by a later call, the user may have typed into it. */
  protected focusFirstField(): void {
    const active = document.activeElement;

    focusFirstControl(this.element.querySelector('.ResourceForm'));

    if (document.activeElement !== active) $(document.activeElement!).trigger('select');
  }

  /** `novalidate`, so the browser never blocks a submit the server would accept. */
  wrapper(children: Mithril.Children): Mithril.Children {
    return (
      <form novalidate onsubmit={this.onsubmit.bind(this)}>
        {children}
      </form>
    );
  }

  className(): string {
    return `ResourceFormModal ResourceFormModal--${this.attrs.definition.type} Modal--small`;
  }

  title(): Mithril.Children {
    const model = this.attrs.model;

    return model?.exists
      ? app.translator.trans('core.admin.resource.form.edit_title', { name: this.attrs.definition.recordLabel(model) })
      : app.translator.trans('core.admin.resource.form.create_title', { label: this.attrs.definition.label(1) });
  }

  content(): Mithril.Children {
    return <div className="Modal-body">{this.body()}</div>;
  }

  body(): Mithril.Children {
    if (this.loadError) {
      return <div className="ResourceForm ResourceForm--error">{app.translator.trans('core.lib.resource.form.load_error')}</div>;
    }

    if (!this.formState) {
      return <LoadingIndicator />;
    }

    return (
      <div className={classList('ResourceForm', `ResourceForm--${this.attrs.definition.type}`)}>
        <Form>{groupFormItems(this.formState, this.fields())}</Form>
      </div>
    );
  }

  /**
   * One item per visible field, keyed by field name, then `errors` (server errors no field took, if any)
   * and `submit`. Empty while loading.
   */
  fields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const state = this.formState;

    if (!state) return items;

    Object.entries(state.visibleFields().toObject()).forEach(([key, item]) => {
      items.add(key, this.fieldView(key, item.content as Field<M>), item.priority);
    });

    if (state.errors['*']) {
      items.add('errors', <div className="ResourceForm-errors Form-group">{renderFieldError(state.errors['*'])}</div>, -5);
    }

    items.add(
      'submit',
      <div className="Form-group Form-controls">
        <Button className="Button Button--primary" type="submit" loading={this.loading} disabled={!state.dirtyKeys().length}>
          {app.translator.trans('core.lib.resource.form.submit_button')}
        </Button>
      </div>,
      -10
    );

    return items;
  }

  fieldView(key: string, field: Field<M>): Mithril.Children {
    return renderFormField(this.formState!, this.inputs, key, field);
  }

  data(): SaveData {
    return this.formState?.buildSaveData() ?? {};
  }

  submitData(): SaveData {
    return this.data();
  }

  onsubmit(e: SubmitEvent): void {
    e.preventDefault();

    const state = this.formState;

    if (!state || this.loading) return;

    this.loading = true;
    this.alertAttrs = null;

    state
      .save(this.submitData())
      .then((model) => this.onsaved(model))
      .catch((error) => {
        // Field errors are in `formState.errors`; other request errors got core's alert.
        if (!(error instanceof ValidationError || error instanceof RequestError)) throw error;

        // Fields disabled while loading can't take focus.
        this.loading = false;
        m.redraw.sync();
        focusFirstInvalidField(this.element);
      })
      .finally(() => this.loaded());
  }

  onsaved(model: M): void {
    this.attrs.onsaved?.(model);
    this.hide();
  }
}
