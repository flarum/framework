import type Mithril from 'mithril';
import type Model from '../Model';
import type Stream from '../utils/Stream';
import type { CommonFieldOptions } from '../components/FormGroup';
import type ResourceFormState from './ResourceFormState';
import type RequestError from '../utils/RequestError';

export type FieldKind = 'string' | 'integer' | 'number' | 'boolean' | 'date' | 'datetime' | 'array' | 'toOne' | 'toMany';

export type FormMode = 'create' | 'update';

/** A client check is never stricter than the server's; a rule it cannot check that way is skipped. */
export interface FieldConstraints {
  /** Server-translated custom messages, by the constraint they belong to. */
  messages?: Record<string, string>;
  minLength?: number;
  maxLength?: number;
  /**
   * A JS `RegExp` source, always compiled in unicode mode. JS `\s` also matches Unicode whitespace, so
   * the server may still reject a value that passes here.
   */
  pattern?: string;
  patternFlags?: string;
  /** Sent instead of `pattern` when there are several; the value must match all of them. */
  patterns?: { pattern: string; flags?: string }[];
  enum?: string[];
  /** Unknown formats are not checked. */
  format?: 'email' | 'uri' | 'uuid' | 'ulid' | 'ip' | 'ipv4' | 'ipv6' | 'hex-color' | (string & {});
  minimum?: number;
  maximum?: number;
  exclusiveMinimum?: number;
  exclusiveMaximum?: number;
  multipleOf?: number;
  /** The value must be a whole number; `kind` alone does not say so. */
  integer?: boolean;
  minItems?: number;
  maxItems?: number;
  items?: { enum?: string[] };
  accepted?: boolean;
  declined?: boolean;
  /** If sent, the value must not be empty. */
  filled?: boolean;
  /** The key must be sent, even empty. Not checked client-side. */
  present?: boolean;
}

/**
 * One of Laravel's conditional required rules. `if`, `unless`, `ifAccepted` and `ifDeclined` read only
 * `fields[0]`. A `null` in `values` matches a null or missing value, in a `requiredWhen` `unless` also
 * `''` and `[]`. A `requiredWhen` `if` on an absent value is left to the server.
 */
export interface RequiredCondition {
  rule: 'with' | 'withAll' | 'without' | 'withoutAll' | 'if' | 'unless' | 'ifAccepted' | 'ifDeclined';
  fields: string[];
  /** `if` and `unless` only. */
  values?: Array<string | null>;
}

/** The hints a field sets with `FlarumField::ui()`. */
export interface FieldUiHints {
  /** `true` shows a column, a number shows one with that priority, `false` hides it. */
  column?: boolean | number;
  /** The attribute that labels a related record. */
  display?: string;
  /**
   * The input type of a string or array field: `'color'`, or a type with a renderer on the form's
   * `InputFactory` or known to `FormGroup`. `'hidden'` gives no input, for any kind. An array field has
   * no input without a widget.
   */
  widget?: 'hidden' | 'color' | 'icon' | (string & {});
  placeholder?: string;
  help?: string;
  /** The column starts hidden; the columns menu can show it. */
  hidden?: boolean;
  /** The input is shown only while any condition holds for the form's values. */
  visibleWhen?: RequiredCondition[];
  /** Show the required mark without checking it client-side, for `requiredConditional` fields. */
  markRequired?: boolean;
  /** The legend of a fieldset; fields of one group render together. */
  group?: string;
  /** Higher first; declaration order by default. */
  priority?: number;
  [key: string]: unknown;
}

/**
 * One field of a resource descriptor. The server omits keys that hold their default; read `writable`
 * and `required` through `isWritable()` and `isRequired()`.
 */
export interface FieldDescriptor {
  name: string;
  kind: FieldKind;
  label: string;
  /** Default `true`. */
  visible?: boolean;
  writable?: { create?: boolean; update?: boolean };
  required?: { create?: boolean; update?: boolean };
  /** Required when any condition holds. */
  requiredWhen?: { create?: RequiredCondition[]; update?: RequiredCondition[] };
  /** A required rule only the server can evaluate, e.g. `Rule::requiredIf(closure)`. */
  requiredConditional?: boolean;
  nullable?: boolean;
  sortable?: boolean;
  /** `writable` or `required` depends on the actual record; the flags are a best guess. */
  conditional?: boolean;
  constraints?: FieldConstraints;
  /** Replaces `constraints` in update mode; read both through `constraintsFor()`. */
  constraintsOnUpdate?: FieldConstraints;
  /** Also sent without `constraints.enum`; values without a label show as they are. */
  enumLabels?: Record<string, string>;
  relationship?: { types: string[] };
  /** What the Create endpoint fills in when the field is absent; scalar kinds only. */
  default?: string | number | boolean;
  ui?: FieldUiHints;
}

export interface FilterDescriptor {
  key: string;
  label?: string;
  kind: 'string' | 'boolean' | 'enum' | 'relationship' | 'date' | 'number';
  /** A JSON Schema fragment for one value. */
  schema?: Record<string, unknown>;
  enum?: string[];
  enumLabels?: Record<string, string>;
  related?: string;
  /** The value is a comma-separated list. */
  multiple?: boolean;
  /**
   * `date` and `number` only: the value is `from..to`, either side may be empty; dates as `YYYY-MM-DD`.
   */
  range?: boolean;
  /** Always shown, never cleared. */
  required?: boolean;
  /** The value when the URL and the saved view have none. */
  default?: string;
  /** Whether `filter[-key]` negates it. */
  negatable?: boolean;
}

/** The attributes of `GET /api/resource-schemas/{type}`, which depend on the actor. */
export interface ResourceDescriptor {
  schemaVersion: number;
  endpoint: string;
  label?: { one: string; other: string };
  /**
   * Attributes telling whether the actor may edit or delete a record; without one there is no such
   * built-in row action.
   */
  rowAbilities?: { edit?: string; delete?: string };
  capabilities: { list: boolean; create: boolean; delete?: boolean };
  pagination?: { defaultLimit: number; maxLimit: number };
  defaultSort?: string;
  /** Whether `filter[q]` searches this type. */
  search?: boolean;
  sorts?: string[];
  filters?: FilterDescriptor[];
  fields: FieldDescriptor[];
}

export type SaveData = Record<string, unknown> & { relationships?: Record<string, Model | Model[] | null> };

export interface FieldContext<M extends Model, V> {
  stream: Stream<V>;
  model: M | null;
  error?: string;
  form: ResourceFormState<M>;
}

/**
 * An input by type name plus its attrs, e.g. `{ type: 'relation', related: 'groups', multiple: true }`.
 * Rendered by an `InputFactory`.
 */
export interface InputSpec extends CommonFieldOptions {
  type: string;
  [attribute: string]: any;
}

/** What an input renderer gets besides its spec. Filter inputs only get the name, stream and label. */
export interface InputContext<V = unknown> {
  name: string;
  stream: Stream<V>;
  label?: Mithril.Children;
  help?: Mithril.Children;
  required?: boolean;
  error?: string;
  /** The id of the field's error message, for the control's `aria-describedby` while `error` is set. */
  errorId?: string;
  descriptor?: FieldDescriptor;
  model?: Model | null;
  form?: ResourceFormState<any>;
}

export type InputRenderer = (spec: InputSpec, ctx: InputContext<any>) => Mithril.Children;

export interface FieldColumn<M extends Model> {
  render?(model: M): Mithril.Children;
  sort?: string;
  /** Default: the field's own priority. */
  priority?: number;
  /** Starts hidden until the user shows it. */
  hidden?: boolean;
}

/**
 * One entry of a resource's field registry: a table column and a form input. `false` leaves the field
 * out of that view.
 */
export interface Field<M extends Model, V = unknown> {
  label: Mithril.Children;
  column?: false | FieldColumn<M>;
  input?: false | InputSpec | ((ctx: FieldContext<M, V>) => Mithril.Children);
  value?(model: M | null): V;
  /** `initial` is the value the form started with. */
  serialize?(value: V, initial?: V): SaveData;
  /**
   * `values` are the form's current input values, undefined outside forms and while the form builds its
   * streams; return true then if the field depends only on them.
   */
  when?(model: M | null, values?: Record<string, unknown>): boolean;
  /**
   * More paths to claim server errors for, besides the field's key: each a path below
   * `/data/attributes` or `/data/relationships`. `translationMap/de` also claims what is below it, such
   * as `translationMap/de/name`. Build one with `errorKey()` when a segment can contain `/` or `~`.
   */
  errorKeys?: string[];
  /**
   * The client-side errors of the form value, in place of the descriptor check. For a form value that
   * is not the attribute's value, e.g. a locale map. A `path` names the part an error is about, for
   * `onclienterrors()`; only the messages are shown.
   *
   * Called for every shown field, changed or not, unless its descriptor is `conditional`. Like the
   * descriptor check, return nothing when neither `ctx.dirty` nor `ctx.includeUnchanged`.
   */
  validate?(value: V, ctx: FieldValidationContext<M, V>): Array<string | FieldError>;
  /**
   * Called when the server rejects a save (422/403), with every error by field key and the unmatched
   * ones under `'*'`. For fields whose state spans more than one input.
   */
  onerrors?(errors: Record<string, ResolvedError[]>, form: ResourceFormState<any>): void;
  /**
   * Called when `save()` stops at client-side validation, with every invalid field's errors by key,
   * e.g. to bring an erroring part (`path`) into view.
   */
  onclienterrors?(errors: Record<string, FieldError[]>, form: ResourceFormState<any>): void;
  /** Replaces the snapshot comparison, for a form value that is not plain data, e.g. a chosen file. */
  isChanged?(value: V, initial: V): boolean;
  /**
   * Save what the record's own request does not carry, e.g. an upload; give the field a `serialize()`
   * that returns `{}`. Called for a changed field that is shown, once the record is saved. Pass
   * `errorHandler` to the request, so its 422 and 403 errors land on the form's fields. A rejection
   * rejects `save()` and keeps the value as a change, so saving again retries it.
   */
  afterSave?(model: M, value: V, ctx: { form: ResourceFormState<M>; errorHandler: (error: RequestError) => void | false }): Promise<unknown> | void;
  /** Present when the field was inferred. */
  descriptor?: FieldDescriptor;
}

export interface FieldError {
  message: string;
  /**
   * The part of the form value the message is about, e.g. a locale code. For a server error, the
   * decoded pointer below the field's claim.
   */
  path?: string;
}

/** A JSON:API error of a failed save, resolved onto a field by `mapErrors()`. */
export interface ResolvedError extends FieldError {
  /** The error's `source.pointer`, as sent. */
  pointer?: string;
  error: JsonApiError;
}

export interface FieldValidationContext<M extends Model, V = unknown> {
  key: string;
  form: ResourceFormState<M>;
  descriptor?: FieldDescriptor;
  mode: FormMode;
  initial: V;
  /** `form.values()`, which conditional required rules are checked against. */
  values: Record<string, unknown>;
  /** Whether unchanged values are checked too. Only while creating: on save, and on blur once the field shows a client-side error. */
  includeUnchanged: boolean;
  /** Whether the field's value changed, i.e. is sent. */
  dirty: boolean;
  /**
   * The descriptor check of one value, by default against the field's own descriptor (no errors without
   * one) and `values`; `sent` defaults to `dirty`.
   */
  check(value: unknown, descriptor?: FieldDescriptor, options?: { values?: Record<string, unknown>; sent?: boolean }): string[];
}

export type InputResolver = (descriptor: FieldDescriptor) => Partial<Field<any>> | null;

/**
 * `descriptor` is the same-named field's, if any. Return `null` to fall through to the next resolver.
 */
export type FilterResolver = (filter: FilterDescriptor, descriptor: FieldDescriptor | null) => Filter['input'] | null;

export interface FilterContext {
  stream: Stream<string>;
}

/** A list filter, sent as `filter[{key}]`. An empty value is omitted. */
export interface Filter {
  label: Mithril.Children;
  input: InputSpec | ((ctx: FilterContext) => Mithril.Children);
  kind?: FilterDescriptor['kind'];
  /**
   * Send "No" (`'0'`) as `filter[-key]=1`: filters such as suspend's `suspended` ignore the value. An
   * inferred filter takes the descriptor's `negatable`, else true when it or its same-named field is
   * boolean.
   */
  negatable?: boolean;
  /** Always shown and never cleared; the list falls back to `default` while it has no value. */
  required?: boolean;
  /** The value when neither the URL nor the saved view has one. */
  default?: string;
  /** Leaves records out of a relationship filter's menu, e.g. a group no user can be in. */
  exclude?: (model: Model) => boolean;
  /** Leave this filter to the search box when a gambit of the same key covers it. Default true. */
  hideWhenSearchable?: boolean;
}

export interface JsonApiError {
  status?: string;
  code?: string;
  title?: string;
  detail?: string;
  source?: { pointer?: string; parameter?: string };
}
