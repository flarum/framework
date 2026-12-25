import app from '../app';
import Component, { type ComponentAttrs } from '../Component';
import Button from '../components/Button';
import Form from '../components/Form';
import LoadingIndicator from '../components/LoadingIndicator';
import type Model from '../Model';
import ItemList from '../utils/ItemList';
import classList from '../utils/classList';
import RequestError from '../utils/RequestError';
import type Mithril from 'mithril';
import { constraintsFor } from './constraints';
import { snapshot } from './field';
import type InputFactory from './inputs/InputFactory';
import type ResourceDefinition from './ResourceDefinition';
import ResourceFormState from './ResourceFormState';
import type { Field, FieldContext, FieldDescriptor, FormMode, InputSpec } from './types';
import { ValidationError } from './validation';

/** The first text field inside `root`, else its first control; null when focus is already in one. */
function controlToFocus(root: Element): HTMLElement | null {
  const active = document.activeElement;

  if (active && root.contains(active) && active.matches('input, select, textarea')) return null;

  const typable = 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=search]):not([disabled]), textarea:not([disabled])';
  const any = 'input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])';

  return root.querySelector<HTMLElement>(typable) ?? root.querySelector<HTMLElement>(any);
}

/** Focus the first text field inside `root`, else its first control, unless focus is already in one. */
export function focusFirstControl(root: Element | null | undefined): void {
  if (root) controlToFocus(root)?.focus();
}

/**
 * Focus the first field with an error inside `root` that can take the focus; not every input has a
 * control. A radio group is entered at its chosen option, as with Tab.
 */
export function focusFirstInvalidField(root: Element): void {
  for (const field of Array.from(root.querySelectorAll('.ResourceForm-field.has-error'))) {
    let control = controlToFocus(field);

    if (control instanceof HTMLInputElement && control.type === 'radio') {
      const { name } = control;
      const chosen = field.querySelectorAll<HTMLInputElement>('input[type=radio]:checked:not([disabled])');

      control = Array.from(chosen).find((radio) => radio.name === name) ?? control;
    }

    // Once: leaving a control validates its field, which clears the error of an unchanged one.
    control?.focus();

    if (field.contains(document.activeElement)) return;
  }
}

/** `id` is what the field's control points at with `aria-describedby`. */
export function renderFieldError(error: string, id?: string): Mithril.Children {
  return (
    <div className="ResourceForm-error helpText" id={id} role="alert">
      {error.split('\n').map((line) => (
        <div>{line}</div>
      ))}
    </div>
  );
}

/**
 * The native input attributes a field's constraints imply. Resource forms are `novalidate`, so these
 * never block a submit the server would accept. No `maxlength`: it counts UTF-16 units and cuts text
 * off, where the server counts characters.
 */
export function nativeAttrs(descriptor: FieldDescriptor, mode: FormMode): Record<string, string | number> {
  const constraints = constraintsFor(descriptor, mode);
  const attrs: Record<string, string | number> = {};

  if (descriptor.kind === 'string' && constraints.minLength !== undefined) attrs.minlength = constraints.minLength;

  if (descriptor.kind === 'integer' || descriptor.kind === 'number') {
    if (constraints.minimum !== undefined) attrs.min = constraints.minimum;
    if (constraints.maximum !== undefined) attrs.max = constraints.maximum;
    attrs.step = constraints.multipleOf ?? (descriptor.kind === 'integer' ? 1 : 'any');
  }

  return attrs;
}

/**
 * The spec's own attributes win, except those an inferred input took from the create-mode constraints
 * (or its default `step`), which follow the mode.
 */
function withNativeAttrs(spec: InputSpec, descriptor: FieldDescriptor | undefined, mode: FormMode): InputSpec {
  if (!descriptor) return spec;

  const attrs = nativeAttrs(descriptor, mode);
  const inferred = nativeAttrs(descriptor, 'create');
  const own: InputSpec = { ...spec };

  Object.keys({ ...inferred, ...attrs }).forEach((key) => {
    if (own[key] !== undefined && (own[key] === inferred[key] || (key === 'step' && own.step === (descriptor.kind === 'integer' ? 1 : 'any')))) {
      delete own[key];
    }
  });

  return { ...attrs, ...own };
}

/**
 * Only an `enum` makes the input depend on the mode: a lower length limit must not turn a textarea
 * into a text input. A type or choices the definition set itself stay.
 */
function inputInMode<M extends Model>(spec: InputSpec, descriptor: FieldDescriptor | undefined, state: ResourceFormState<M>): InputSpec {
  const constraints = descriptor?.constraintsOnUpdate;

  if (!constraints || state.isCreating() || !(constraints.enum || descriptor.constraints?.enum)) return spec;

  const created = state.definition.fieldInput(descriptor)?.input;
  const updated = state.definition.fieldInput({ ...descriptor, constraints })?.input;

  if (typeof created !== 'object' || typeof updated !== 'object') return spec;
  if (spec.type !== created.type || snapshot(spec.choices) !== snapshot(created.choices)) return spec;

  const own = Object.entries(spec).filter(([key, value]) => !(key in created) || snapshot(value) !== snapshot(created[key]));

  return { ...updated, ...Object.fromEntries(own) };
}

/** One visible field with its error below; blur validates it. */
export function renderFormField<M extends Model>(
  state: ResourceFormState<M>,
  inputs: InputFactory,
  key: string,
  field: Field<M>,
  errorView: (error: string, id?: string) => Mithril.Children = renderFieldError
): Mithril.Children {
  const error = state.errors[key];
  const errorId = `${state.domId}-${key}-error`;
  const descriptor = field.descriptor;
  const required = state.isRequired(key) || !!descriptor?.ui?.markRequired;
  const help = descriptor?.ui?.help;
  const className = classList('ResourceForm-field', `ResourceForm-field--${key}`, required && 'ResourceForm-field--required', error && 'has-error');

  if (typeof field.input === 'function') {
    const ctx: FieldContext<M, unknown> = { stream: state.stream(key), model: state.model, error, form: state };

    return (
      <div className={classList('Form-group', className)} onfocusout={() => state.validateField(key)}>
        {field.label && <label>{field.label}</label>}
        {help && <div className="helpText">{help}</div>}
        {field.input(ctx)}
        {error && errorView(error, errorId)}
      </div>
    );
  }

  const input = withNativeAttrs(inputInMode(field.input as InputSpec, descriptor, state), descriptor, state.mode());

  return (
    <div className={className} onfocusout={() => state.validateField(key)}>
      {inputs.render(input, {
        name: key,
        stream: state.stream(key),
        label: field.label,
        help: input.help ?? help,
        required,
        error,
        errorId,
        descriptor,
        model: state.model,
        form: state,
      })}
      {error && errorView(error, errorId)}
    </div>
  );
}

/**
 * Lays out a form's items: fields with a `ui.group` go into one fieldset per group, after the other
 * fields and before the items with a negative priority (errors, submit).
 */
export function groupFormItems<M extends Model>(state: ResourceFormState<M>, items: ItemList<Mithril.Children>): Mithril.Children[] {
  const entries = Object.entries(items.toObject()).sort(([, first], [, second]) => second.priority - first.priority);
  const visible = state.visibleFields();
  const groups = new Map<string, Mithril.Children[]>();
  const before: Mithril.Children[] = [];
  const after: Mithril.Children[] = [];

  entries.forEach(([key, item]) => {
    const group = visible.has(key) ? visible.get(key).descriptor?.ui?.group : undefined;

    if (typeof group === 'string' && group !== '') {
      if (!groups.has(group)) groups.set(group, []);
      groups.get(group)!.push(item.content as Mithril.Children);
    } else {
      (item.priority < 0 ? after : before).push(item.content as Mithril.Children);
    }
  });

  const fieldsets = [...groups].map(([legend, children]) => (
    <fieldset className="ResourceForm-group FieldSet">
      <legend className="FieldSet-label">{legend}</legend>
      <div className="FieldSet-items">{children}</div>
    </fieldset>
  ));

  return [...before, ...fieldsets, ...after];
}

export interface ResourceFormAttrs<M extends Model> extends ComponentAttrs {
  definition: ResourceDefinition<M>;
  /** The record to edit; omit or null to create one. */
  model?: M | null;
  onsaved?: (model: M) => void;
  /** Called once the state is ready. */
  onstate?: (state: ResourceFormState<M>) => void;
  /** Render the submit button. Default true. */
  submit?: boolean;
  /** Focus the first control once the form has rendered, unless focus is already in one. */
  autofocus?: boolean;
  /** The input factory for this form. Default `definition.formInputs()`. */
  inputs?: InputFactory;
}

/**
 * An inline form for one record. Field errors show under their field, the others above the submit
 * button.
 */
export default class ResourceForm<M extends Model = Model, Attrs extends ResourceFormAttrs<M> = ResourceFormAttrs<M>> extends Component<Attrs> {
  formState: ResourceFormState<M> | null = null;
  loadError: boolean = false;
  protected focused: boolean = false;
  protected root: Element | null = null;
  /** Set together with `formState`. */
  inputs!: InputFactory;

  oninit(vnode: Mithril.Vnode<Attrs, this>) {
    super.oninit(vnode);

    ResourceFormState.create<M>(this.attrs.definition, this.attrs.model ?? null).then(
      (state) => {
        this.inputs = this.attrs.inputs ?? this.attrs.definition.formInputs();
        this.formState = state;
        this.attrs.onstate?.(state);
        m.redraw();
      },
      () => {
        this.loadError = true;
        m.redraw();
      }
    );
  }

  onupdate(vnode: Mithril.VnodeDOM<Attrs, this>) {
    super.onupdate(vnode);

    this.root = vnode.dom;

    if (this.attrs.autofocus && this.formState && !this.focused) {
      this.focused = true;
      // `this.element` still is the loading indicator: Component sets it in `oncreate` only.
      this.autofocus(vnode.dom);
    }
  }

  /** Override to focus another control than the first. */
  autofocus(root: Element): void {
    focusFirstControl(root);
  }

  view(): Mithril.Children {
    if (this.loadError) {
      return <div className="ResourceForm ResourceForm--error">{app.translator.trans('core.lib.resource.form.load_error')}</div>;
    }

    if (!this.formState) {
      return <LoadingIndicator />;
    }

    return (
      <form className={classList('ResourceForm', `ResourceForm--${this.attrs.definition.type}`)} novalidate onsubmit={this.onsubmit.bind(this)}>
        <Form>{groupFormItems(this.formState, this.items())}</Form>
      </form>
    );
  }

  items(): ItemList<Mithril.Children> {
    const state = this.formState!;
    const items = new ItemList<Mithril.Children>();

    Object.entries(state.visibleFields().toObject()).forEach(([key, item]) => {
      items.add(key, this.fieldView(key, item.content as Field<M>), item.priority);
    });

    if (state.errors['*']) {
      items.add('errors', <div className="ResourceForm-errors Form-group">{this.errorView(state.errors['*'])}</div>, -90);
    }

    if (this.attrs.submit ?? true) {
      items.add(
        'submit',
        <div className="Form-group ResourceForm-submit">
          <Button type="submit" className="Button Button--primary" loading={state.saving} disabled={!state.dirtyKeys().length}>
            {app.translator.trans('core.lib.resource.form.submit_button')}
          </Button>
        </div>,
        -100
      );
    }

    return items;
  }

  fieldView(key: string, field: Field<M>): Mithril.Children {
    return renderFormField(this.formState!, this.inputs, key, field, this.errorView.bind(this));
  }

  focusFirstInvalid(): void {
    if (this.root) focusFirstInvalidField(this.root);
  }

  errorView(error: string, id?: string): Mithril.Children {
    return renderFieldError(error, id);
  }

  async onsubmit(event: Event): Promise<void> {
    event.preventDefault();

    const state = this.formState;

    if (!state || state.saving) return;

    try {
      const model = await state.save();
      this.attrs.onsaved?.(model);
    } catch (error) {
      // Field errors are in `state.errors`; other request errors got core's alert.
      if (!(error instanceof ValidationError || error instanceof RequestError)) throw error;

      m.redraw.sync();
      this.focusFirstInvalid();
    }
  }
}
