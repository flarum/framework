import type { FieldConstraints, FieldDescriptor, FormMode, RequiredCondition } from './types';

/**
 * Whether a value counts as absent, as Laravel's `required` sees it: `null`, `undefined`, a blank
 * string or an empty array. As on the server, only the required rules apply to an absent value.
 */
export function isAbsent(value: unknown): boolean {
  return value === null || value === undefined || (typeof value === 'string' && value.trim() === '') || (Array.isArray(value) && !value.length);
}

/**
 * The field's constraints in `mode`: `constraintsOnUpdate` replaces `constraints` on update.
 */
export function constraintsFor(descriptor: FieldDescriptor, mode: FormMode): FieldConstraints {
  return (mode === 'update' ? descriptor.constraintsOnUpdate : undefined) ?? descriptor.constraints ?? {};
}

const ACCEPTED: Array<string | null> = ['yes', 'on', '1', 'true'];
const DECLINED: Array<string | null> = ['no', 'off', '0', 'false'];

/**
 * A value as Laravel compares it in `required_if` / `unless`: a boolean matches `'true'` or
 * `'false'` only, a missing value null, everything else its string form.
 */
function comparable(value: unknown): string | null {
  return value === null || value === undefined ? null : String(value);
}

/**
 * Whether one `requiredWhen` or `ui.visibleWhen` condition holds for the given form values, keyed
 * by field name. A field missing from `values` (hidden, or not in the form) is absent. Presence
 * follows Laravel: not null, not a blank string, not an empty array. A `null` in the `values` of
 * `if` / `unless` matches a null or missing value; `isRequired()` leaves such an `if` to the server.
 */
export function conditionHolds(condition: RequiredCondition, values: Record<string, unknown>): boolean {
  const present = (name: string) => !isAbsent(values[name]);
  const [first] = condition.fields;
  const value = comparable(values[first]);
  const equals = () => (condition.values ?? []).includes(value);

  switch (condition.rule) {
    case 'with':
      return condition.fields.some(present);
    case 'withAll':
      return condition.fields.every(present);
    case 'without':
      return !condition.fields.every(present);
    case 'withoutAll':
      return !condition.fields.some(present);
    case 'if':
      return equals();
    case 'unless':
      return !equals();
    case 'ifAccepted':
      return ACCEPTED.includes(value);
    case 'ifDeclined':
      return DECLINED.includes(value);
    default:
      return false;
  }
}

/**
 * Whether the field is required in `mode`: unconditionally (`required`), or because one of its
 * `requiredWhen` conditions holds for `values` (the form's current values by field name; omitted
 * means an empty form). `requiredConditional` adds nothing here: the server decides those, and
 * whether an `if` on a null value applies.
 */
export function isRequired(descriptor: FieldDescriptor, mode: FormMode, values: Record<string, unknown> = {}): boolean {
  if (descriptor.required?.[mode]) return true;

  return (descriptor.requiredWhen?.[mode] ?? []).some(
    // Laravel skips `required_if` when the other field is not sent, as an untouched null is not.
    (condition) => !(condition.rule === 'if' && (values[condition.fields[0]] ?? null) === null) && conditionHolds(condition, values)
  );
}
