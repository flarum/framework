import type Mithril from 'mithril';
import type Model from '../Model';
import type Stream from '../utils/Stream';
import type { CommonFieldOptions } from '../components/FormGroup';
import type ResourceFormState from './ResourceFormState';
import type RequestError from '../utils/RequestError';

export type FieldKind = 'string' | 'integer' | 'number' | 'boolean' | 'date' | 'datetime' | 'array' | 'toOne' | 'toMany';

export type FormMode = 'create' | 'update';

/** A client check should never be stricter than the server's; a rule it can't check that way is skipped. */
export interface FieldConstraints {
  /** Custom messages by constraint name. */
  messages?: Record<string, string>;
  minLength?: number;
  maxLength?: number;
  /** A JS `RegExp` source, compiled in unicode mode. */
  pattern?: string;
  patternFlags?: string;
  /** Sent instead of `pattern` when the value must match several. */
  patterns?: { pattern: string; flags?: string }[];
  enum?: string[];
  /** Unknown formats are not checked. */
  format?: 'email' | 'uri' | 'uuid' | 'ulid' | 'ip' | 'ipv4' | 'ipv6' | 'hex-color' | (string & {});
  minimum?: number;
  maximum?: number;
  exclusiveMinimum?: number;
  exclusiveMaximum?: number;
  multipleOf?: number;
  /** Must be a whole number; `kind` alone does not say so. */
  integer?: boolean;
  minItems?: number;
  maxItems?: number;
  items?: { enum?: string[] };
  accepted?: boolean;
  declined?: boolean;
  /** Must not be empty if sent. */
  filled?: boolean;
  /** Must be sent, even empty; only the server checks it. */
  present?: boolean;
}

/** One of Laravel's conditional required rules. The `if…` and `unless` rules read only `fields[0]`. */
export interface RequiredCondition {
  rule: 'with' | 'withAll' | 'without' | 'withoutAll' | 'if' | 'unless' | 'ifAccepted' | 'ifDeclined';
  fields: string[];
  /**
   * `if` and `unless` only; null matches a missing value. In `requiredWhen`, `unless` also matches
   * '' and [] with null, and an `if` on an empty value is left to the server.
   */
  values?: Array<string | null>;
}

/** The hints a field sets with `FlarumField::ui()`. */
export interface FieldUiHints {
  /** A number is the column's priority; `false` hides the column. */
  column?: boolean | number;
  /** The attribute that labels a related record. */
  display?: string;
  /** The input type, as `FormGroup` or the form's `InputFactory` knows it; `'hidden'` gives no input. */
  widget?: 'hidden' | 'color' | 'icon' | (string & {});
  placeholder?: string;
  help?: string;
  /** The column starts hidden; the columns menu can show it. */
  hidden?: boolean;
  /** The input shows only while one of them holds. */
  visibleWhen?: RequiredCondition[];
  /** Show the required mark although only the server checks it. */
  markRequired?: boolean;
  /** The legend of the fieldset the field goes into. */
  group?: string;
  /** Higher first; declaration order by default. */
  priority?: number;
  [key: string]: unknown;
}

/** Defaults are omitted: read `writable` and `required` through `isWritable()` and `isRequired()`. */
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
  /** Only the server can tell whether it is required. */
  requiredConditional?: boolean;
  nullable?: boolean;
  sortable?: boolean;
  /** `writable` or `required` depends on the record; the flags are a best guess. */
  conditional?: boolean;
  constraints?: FieldConstraints;
  /** Replaces `constraints` in update mode, see `constraintsFor()`. */
  constraintsOnUpdate?: FieldConstraints;
  /** Values without a label show as they are. */
  enumLabels?: Record<string, string>;
  relationship?: { types: string[] };
  /** What the Create endpoint fills in when the field is absent. */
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
  /** The value is `from..to`, either side may be empty; dates as `YYYY-MM-DD`. */
  range?: boolean;
  /** Always shown, never cleared. */
  required?: boolean;
  /** The value when the URL and the saved view have none. */
  default?: string;
  /** `filter[-key]` negates it. */
  negatable?: boolean;
}

/** The attributes of `GET /api/resource-schemas/{type}`, for the current actor. */
export interface ResourceDescriptor {
  schemaVersion: number;
  endpoint: string;
  label?: { one: string; other: string };
  /** The record attributes that allow the built-in row actions; without one there is no such action. */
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

/** An input type plus its attrs, e.g. `{ type: 'relation', related: 'groups', multiple: true }`. */
export interface InputSpec extends CommonFieldOptions {
  type: string;
  [attribute: string]: any;
}

/** Filter inputs only get the name, stream and label. */
export interface InputContext<V = unknown> {
  name: string;
  stream: Stream<V>;
  label?: Mithril.Children;
  help?: Mithril.Children;
  required?: boolean;
  error?: string;
  /** The id of the field's error message, for `aria-describedby`. */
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

/** A table column and a form input; `false` leaves the field out of that view. */
export interface Field<M extends Model, V = unknown> {
  label: Mithril.Children;
  column?: false | FieldColumn<M>;
  input?: false | InputSpec | ((ctx: FieldContext<M, V>) => Mithril.Children);
  value?(model: M | null): V;
  /** `initial` is the value the form started with. */
  serialize?(value: V, initial?: V): SaveData;
  /** `values` is undefined while the form picks its fields; return true then if only they decide. */
  when?(model: M | null, values?: Record<string, unknown>): boolean;
  /** More paths below `/data/attributes` or `/data/relationships` to claim server errors for, see `errorKey()`. */
  errorKeys?: string[];
  /** Replaces the descriptor check. Return nothing when neither `ctx.dirty` nor `ctx.includeUnchanged`. */
  validate?(value: V, ctx: FieldValidationContext<M, V>): Array<string | FieldError>;
  /** Called when the server rejects a save, with all errors by field key, unmatched ones under `'*'`. */
  onerrors?(errors: Record<string, ResolvedError[]>, form: ResourceFormState<any>): void;
  /** Called when client-side validation stops a save, with all errors by field key. */
  onclienterrors?(errors: Record<string, FieldError[]>, form: ResourceFormState<any>): void;
  /** Replaces the comparison with the initial value, for a value that is not plain data, e.g. a file. */
  isChanged?(value: V, initial: V): boolean;
  /**
   * Called for a changed field once the record is saved, e.g. to upload a file. With `errorHandler`, its
   * request's errors land on the fields. A rejection keeps the change, so saving again retries it.
   */
  afterSave?(model: M, value: V, ctx: { form: ResourceFormState<M>; errorHandler: (error: RequestError) => void | false }): Promise<unknown> | void;
  /** Present when the field was inferred. */
  descriptor?: FieldDescriptor;
}

export interface FieldError {
  message: string;
  /** The part of the form value it is about, e.g. a locale code. */
  path?: string;
}

/** A server error, resolved onto a field by `mapErrors()`. */
export interface ResolvedError extends FieldError {
  pointer?: string;
  error: JsonApiError;
}

export interface FieldValidationContext<M extends Model, V = unknown> {
  key: string;
  form: ResourceFormState<M>;
  descriptor?: FieldDescriptor;
  mode: FormMode;
  initial: V;
  values: Record<string, unknown>;
  /** Whether an unchanged value is checked too, as on save while creating. */
  includeUnchanged: boolean;
  /** Whether the value changed, so is sent. */
  dirty: boolean;
  /** The descriptor check of one value, by default against the field's own descriptor. */
  check(value: unknown, descriptor?: FieldDescriptor, options?: { values?: Record<string, unknown>; sent?: boolean }): string[];
}

export type InputResolver = (descriptor: FieldDescriptor) => Partial<Field<any>> | null;

/** `descriptor` is the same-named field's. Return `null` to fall through to the next resolver. */
export type FilterResolver = (filter: FilterDescriptor, descriptor: FieldDescriptor | null) => Filter['input'] | null;

export interface FilterContext {
  stream: Stream<string>;
}

/** A list filter, sent as `filter[{key}]`. An empty value is omitted. */
export interface Filter {
  label: Mithril.Children;
  input: InputSpec | ((ctx: FilterContext) => Mithril.Children);
  kind?: FilterDescriptor['kind'];
  /** Send "No" (`'0'`) as `filter[-key]=1`, for filters that ignore their value. */
  negatable?: boolean;
  /** Always shown, never cleared. */
  required?: boolean;
  /** The value when neither the URL nor the saved view has one. */
  default?: string;
  /** Leaves records out of a relationship filter's menu. */
  exclude?: (model: Model) => boolean;
  /** Leave the filter to the search box when a gambit covers it. Default true. */
  hideWhenSearchable?: boolean;
}

export interface JsonApiError {
  status?: string;
  code?: string;
  title?: string;
  detail?: string;
  source?: { pointer?: string; parameter?: string };
}
