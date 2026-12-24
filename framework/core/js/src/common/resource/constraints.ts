import type { FieldConstraints, FieldDescriptor, FormMode, RequiredCondition } from './types';

/** Only what PHP's `trim()` strips; JS's also strips Unicode spaces. */
const BLANK = /^[ \n\r\t\v\0]*$/;

/**
 * Whether a value counts as absent, as Laravel's `required` sees it: `null`, `undefined`, a blank
 * string or an empty array. As on the server, only the required rules apply to an absent value.
 */
export function isAbsent(value: unknown): boolean {
  return value === null || value === undefined || (typeof value === 'string' && BLANK.test(value)) || (Array.isArray(value) && !value.length);
}

/**
 * The field's constraints in `mode`: `constraintsOnUpdate` replaces `constraints` on update.
 */
export function constraintsFor(descriptor: FieldDescriptor, mode: FormMode): FieldConstraints {
  return (mode === 'update' ? descriptor.constraintsOnUpdate : undefined) ?? descriptor.constraints ?? {};
}

const ACCEPTED: Array<string | null> = ['yes', 'on', '1', 'true'];
const DECLINED: Array<string | null> = ['no', 'off', '0', 'false'];

/** PHP's numeric strings; JS's `\s` also matches Unicode spaces. */
const NUMERIC = /^[ \t\n\r\v\f]*[+-]?(\d+(\.\d*)?|\.\d+)(e[+-]?\d+)?[ \t\n\r\v\f]*$/i;

type Matches = (value: unknown, listed: string | null) => boolean;

function comparable(value: unknown): string | null {
  return value === null || value === undefined ? null : String(value);
}

/** A listed value in `ui.visibleWhen`; a boolean may be listed as `'1'` / `'0'` too. */
const matchesVisible: Matches = (value, listed) => listed === comparable(value) || (typeof value === 'boolean' && listed === (value ? '1' : '0'));

/** As Laravel's `required_if` / `required_unless`: a boolean is `'true'` / `'false'` only, numbers match by value. */
const matchesRequired: Matches = (value, listed) => {
  const own = comparable(value);

  if (own === listed) return true;
  if (own === null || listed === null || !NUMERIC.test(own) || !NUMERIC.test(listed)) return false;

  // PHP compares integers beyond this exactly.
  return Number(own) === Number(listed) && Math.abs(Number(own)) <= Number.MAX_SAFE_INTEGER;
};

/** An empty field holds '' or [] in the form, but may be sent as null or not at all. */
const matchesUnless: Matches = (value, listed) =>
  (listed === null && (value === '' || (Array.isArray(value) && !value.length))) || matchesRequired(value, listed);

/**
 * Whether one `requiredWhen` or `ui.visibleWhen` condition holds for the given form values, keyed
 * by field name. A field missing from `values` (hidden, or not in the form) is absent. Presence
 * follows Laravel: not null, not a blank string, not an empty array. A `null` in the `values` of
 * `if` / `unless` matches a null or missing value; `isRequired()` leaves such an `if` to the server.
 */
export function conditionHolds(condition: RequiredCondition, values: Record<string, unknown>, matches: Matches = matchesVisible): boolean {
  const present = (name: string) => !isAbsent(values[name]);
  const [first] = condition.fields;
  const value = comparable(values[first]);
  const equals = () => (condition.values ?? []).some((listed) => matches(values[first], listed));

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
 * whether an `if` on an absent value (see `isAbsent()`) applies.
 */
export function isRequired(descriptor: FieldDescriptor, mode: FormMode, values: Record<string, unknown> = {}): boolean {
  if (descriptor.required?.[mode]) return true;

  return (descriptor.requiredWhen?.[mode] ?? []).some(
    // An absent value may be sent as it is, as null or not at all, which `required_if` tells apart.
    (condition) =>
      !(condition.rule === 'if' && isAbsent(values[condition.fields[0]])) &&
      conditionHolds(condition, values, condition.rule === 'unless' ? matchesUnless : matchesRequired)
  );
}
