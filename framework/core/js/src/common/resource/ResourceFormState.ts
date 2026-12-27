import app from '../app';
import type Model from '../Model';
import ItemList from '../utils/ItemList';
import type RequestError from '../utils/RequestError';
import Stream from '../utils/Stream';
import generateElementId from '../utils/generateElementId';
import { conditionHolds, isRequired } from './constraints';
import { isWritable } from './descriptor';
import { mapErrors } from './errors';
import { fieldSave, fieldValue, mergeSaveData, snapshot } from './fieldValues';
import type ResourceDefinition from './ResourceDefinition';
import type { Field, FieldError, FormMode, JsonApiError, ResolvedError, SaveData } from './types';
import { ValidationError, validateValue } from './validation';

/**
 * The editing state of one record. Only changed fields are sent: the server answers 403 for any
 * non-writable field in the payload.
 */
export default class ResourceFormState<M extends Model = Model> {
  /** Null while creating; replaced by the saved record. */
  model: M | null;
  fields: ItemList<Field<M>>;
  streams: Record<string, Stream<unknown>> = {};
  initial: Record<string, unknown> = {};
  errors: Record<string, string> = {};
  saving: boolean = false;
  /** The structured errors behind `errors`. */
  protected errorsByKey = new Map<string, FieldError[]>();
  protected sharedStreams: Record<string, Stream<any>> = {};
  readonly domId: string = generateElementId();

  static async create<M extends Model>(definition: ResourceDefinition<M>, model: M | null = null): Promise<ResourceFormState<M>> {
    await definition.load();

    return new ResourceFormState<M>(definition, model);
  }

  constructor(
    public readonly definition: ResourceDefinition<M>,
    model: M | null = null
  ) {
    this.model = model;
    this.fields = definition.fields();
    this.reset();
  }

  isCreating(): boolean {
    return !this.model?.exists;
  }

  mode(): FormMode {
    return this.isCreating() ? 'create' : 'update';
  }

  /**
   * The fields that get a stream: those with an input whose `when()` passes and, when inferred,
   * writable in the current mode. `when()` gets no form values here.
   */
  inputFields(): ItemList<Field<M>> {
    const fields = new ItemList<Field<M>>();
    const mode = this.mode();

    Object.entries(this.fields.toObject()).forEach(([key, item]) => {
      const field = item.content as Field<M>;

      if (!field.input) return;
      if (field.when && !field.when(this.model)) return;
      if (field.descriptor && !isWritable(field.descriptor, mode)) return;

      fields.add(key, field, item.priority);
    });

    return fields;
  }

  /**
   * The input fields whose `when()` and `ui.visibleWhen` hold for the current values. A hidden field is
   * neither validated nor sent.
   */
  visibleFields(): ItemList<Field<M>> {
    const visible = new ItemList<Field<M>>();
    const inputs = this.inputFields();
    const shown = this.shownKeys();

    Object.entries(inputs.toObject()).forEach(([key, item]) => {
      if (shown.has(key)) visible.add(key, item.content as Field<M>, item.priority);
    });

    return visible;
  }

  isVisible(key: string): boolean {
    return this.shownKeys().has(key);
  }

  isShown(field: Field<M>, values: Record<string, unknown>): boolean {
    if (field.when && !field.when(this.model, values)) return false;

    const conditions = field.descriptor?.ui?.visibleWhen;

    return !conditions?.length || conditions.some((condition) => conditionHolds(condition, values));
  }

  /**
   * A hidden field counts as absent for the others, so hiding one can hide or show another: repeated
   * until nothing changes, and capped because conditions can be circular.
   */
  protected shownKeys(): Set<string> {
    const keys = Object.keys(this.streams).filter((key) => this.fields.has(key));
    let shown = new Set(keys);

    for (let pass = 0; pass <= keys.length; pass++) {
      const values = this.valuesOf(shown);
      const next = new Set(keys.filter((key) => this.isShown(this.fields.get(key), values)));

      if (next.size === shown.size && [...next].every((key) => shown.has(key))) break;

      shown = next;
    }

    return shown;
  }

  /** Every shown input's value by field name, the unchanged ones included. */
  liveValues(): Record<string, unknown> {
    return this.valuesOf(this.shownKeys());
  }

  protected valuesOf(keys: Set<string>): Record<string, unknown> {
    const values: Record<string, unknown> = {};

    keys.forEach((key) => {
      values[this.fields.get(key).descriptor?.name ?? key] = this.streams[key]();
    });

    return values;
  }

  /**
   * A new record's empty field starts from the descriptor default, unless the field has its own
   * `value()`. Being the initial value, it is not sent; the Create endpoint fills in the same.
   */
  reset(): void {
    this.streams = {};
    this.initial = {};
    this.errors = {};
    this.errorsByKey.clear();

    const creating = this.isCreating();

    Object.entries(this.inputFields().toObject()).forEach(([key, item]) => {
      const field = item.content as Field<M>;
      let value = fieldValue(key, field, this.model);

      if (creating && value === null && !field.value && field.descriptor?.default !== undefined) {
        value = field.descriptor.default;
      }

      this.initial[key] = value;
      this.streams[key] = Stream(value);
    });
  }

  /**
   * Form-wide view state several inputs share, created with `initial` on first use. Never sent, and
   * kept across `reset()`.
   */
  shared<V>(key: string, initial: V): Stream<V> {
    return (this.sharedStreams[key] ??= Stream(initial));
  }

  /**
   * The values conditional required rules are checked against: every shown input while creating, only
   * the changed shown ones while updating.
   */
  values(): Record<string, unknown> {
    const values: Record<string, unknown> = {};
    const creating = this.isCreating();
    const visible = this.visibleFields();

    Object.keys(this.streams).forEach((key) => {
      if (!visible.has(key) || (!creating && !this.isDirty(key))) return;

      values[this.fields.get(key).descriptor?.name ?? key] = this.streams[key]();
    });

    return values;
  }

  isRequired(key: string): boolean {
    const descriptor = this.fields.has(key) ? this.fields.get(key).descriptor : undefined;

    return descriptor ? isRequired(descriptor, this.mode(), this.values()) : false;
  }

  stream<V = unknown>(key: string): Stream<V> {
    return this.streams[key] as Stream<V>;
  }

  isDirty(key: string): boolean {
    if (!(key in this.streams)) return false;

    const isChanged = this.fields.get(key).isChanged;

    if (isChanged) return isChanged(this.streams[key](), this.initial[key]);

    return snapshot(this.streams[key]()) !== snapshot(this.initial[key]);
  }

  /** The changed fields that are shown; a hidden field's change is kept but not sent. */
  dirtyKeys(): string[] {
    const visible = this.visibleFields();

    return Object.keys(this.streams).filter((key) => visible.has(key) && this.isDirty(key));
  }

  buildSaveData(): SaveData {
    return mergeSaveData(...this.dirtyKeys().map((key) => fieldSave(key, this.fields.get(key), this.streams[key](), this.initial[key])));
  }

  /**
   * The client-side messages by field key, without showing them. While updating, an unchanged field is
   * only checked by its own `validate()`.
   */
  validate(): Record<string, string[]> {
    return messagesOf(this.validateErrors());
  }

  /** As `validate()`, with the structured errors. */
  validateErrors(): Record<string, FieldError[]> {
    const errors: Record<string, FieldError[]> = {};

    Object.entries(this.visibleFields().toObject()).forEach(([key, item]) => {
      const fieldErrors = this.check(key, item.content as Field<M>, this.isCreating());

      if (fieldErrors.length) errors[key] = fieldErrors;
    });

    return errors;
  }

  /**
   * The errors shown for a field, or under `'*'` the unmatched server errors. `isServerError()` tells
   * the server's from client-side ones.
   */
  fieldErrors(key: string): FieldError[] {
    return this.errorsByKey.get(key) ?? [];
  }

  protected hasClientErrors(key: string): boolean {
    return !!this.errorsByKey.get(key)?.some((error) => !isServerError(error));
  }

  /**
   * Show or clear one field's client-side error, e.g. on blur, and return its messages. An unchanged
   * field is only checked by its own `validate()` or, while creating, if it shows a client-side error,
   * which stays until the field is valid. Client-side errors on other fields are cleared when the new
   * value makes them valid; server errors stay until the next save, or a client-side error on that field.
   */
  validateField(key: string): string[] {
    if (!this.fields.has(key)) return [];

    const fieldErrors = this.check(key, this.fields.get(key), this.isCreating() && this.hasClientErrors(key));

    this.errorsByKey.forEach((_, other) => {
      if (other === key || !this.fields.has(other) || !this.hasClientErrors(other)) return;
      if (this.check(other, this.fields.get(other), this.isCreating()).length) return;

      delete this.errors[other];
      this.errorsByKey.delete(other);
    });

    if (fieldErrors.length) {
      this.setErrors(key, fieldErrors);
    } else if (this.hasClientErrors(key)) {
      delete this.errors[key];
      this.errorsByKey.delete(key);
    }

    return fieldErrors.map((error) => error.message);
  }

  /**
   * One field's client-side errors, none for a hidden or `conditional` field. Not an extension point:
   * give the field a `validate()` instead.
   */
  protected check(key: string, field: Field<M>, includeUnchanged: boolean): FieldError[] {
    const descriptor = field.descriptor;

    if (descriptor?.conditional || !this.isVisible(key)) return [];

    const mode = this.mode();
    const values = this.values();
    const dirty = this.isDirty(key);

    if (field.validate) {
      const errors = field.validate(this.streams[key](), {
        key,
        form: this,
        descriptor,
        mode,
        initial: this.initial[key],
        values,
        includeUnchanged,
        dirty,
        check: (value, fieldDescriptor = descriptor, options = {}) =>
          fieldDescriptor ? validateValue(fieldDescriptor, value, mode, { values, sent: dirty, ...options }) : [],
      });

      return errors.map((error) => (typeof error === 'string' ? { message: error } : error));
    }

    if (!descriptor || (!includeUnchanged && !dirty)) return [];

    return validateValue(descriptor, this.streams[key](), mode, { values, sent: dirty }).map((message) => ({ message }));
  }

  protected setErrors(key: string, errors: FieldError[]): void {
    this.errors[key] = errors.map((error) => error.message).join('\n');
    this.errorsByKey.set(key, errors);
  }

  /**
   * Validate, then save `data` (default: `buildSaveData()`). Invalid fields reject with a
   * `ValidationError` and send nothing. 422 and 403 errors land in `errors` (`'*'` for unmatched ones)
   * instead of the global alert, and the promise still rejects. The changed fields' `afterSave()` run
   * once the record is saved; the first failure rejects, after the others ran.
   */
  async save(data?: SaveData): Promise<M> {
    const invalid = this.validateErrors();

    this.errors = {};
    this.errorsByKey.clear();

    if (Object.keys(invalid).length) {
      Object.entries(invalid).forEach(([key, errors]) => this.setErrors(key, errors));
      this.visibleFields()
        .toArray()
        .forEach((field) => field.onclienterrors?.(invalid, this));
      m.redraw();

      throw new ValidationError(messagesOf(invalid));
    }

    const record = this.model ?? app.store.createRecord<M>(this.definition.type);
    const errorHandler = this.onerror.bind(this);
    // Read before `reset()` replaces the streams.
    const after = this.dirtyKeys()
      .filter((key) => this.fields.get(key).afterSave)
      .map((key) => ({ key, field: this.fields.get(key), value: this.streams[key]() }));

    this.saving = true;

    try {
      const payload = data ?? this.buildSaveData();
      // With only `afterSave()` changes there is nothing to send. A new record's `save()` resolves to
      // the instance the store now holds, not to `record`.
      const saved =
        this.model?.exists && !Object.keys(payload).length ? this.model : ((await record.save(payload, { errorHandler })) as unknown as M);

      this.model = saved;
      this.reset();

      const failures: unknown[] = [];

      for (const { key, field, value } of after) {
        try {
          await field.afterSave!(saved, value, { form: this, errorHandler });
        } catch (error) {
          // Still a change: saving again retries it.
          this.streams[key]?.(value);
          failures.push(error);
        }
      }

      if (failures.length) throw failures[0];

      return saved;
    } finally {
      this.saving = false;
      m.redraw();
    }
  }

  protected onerror(error: RequestError): void | false {
    const errors = error.response?.errors as JsonApiError[] | undefined;

    if ((error.status === 422 || error.status === 403) && errors?.length) {
      const visible = this.visibleFields();

      const resolved = mapErrors(errors, visible);

      Object.entries(resolved).forEach(([key, keyErrors]) => this.setErrors(key, keyErrors));
      visible.toArray().forEach((field) => field.onerrors?.(resolved, this));

      return;
    }

    return false;
  }
}

export function isServerError(error: FieldError): error is ResolvedError {
  return 'error' in error;
}

function messagesOf(errors: Record<string, FieldError[]>): Record<string, string[]> {
  return Object.fromEntries(Object.entries(errors).map(([key, fieldErrors]) => [key, fieldErrors.map((error) => error.message)]));
}
