import type { FieldConstraints, FieldDescriptor, FormMode, RequiredCondition } from './types';

/** What PHP's `trim()` strips; JS's also strips Unicode spaces. */
const BLANK = /^[ \n\r\t\v\0]*$/;

/** As Laravel's `required` sees it. */
export function isAbsent(value: unknown): boolean {
  return value === null || value === undefined || (typeof value === 'string' && BLANK.test(value)) || (Array.isArray(value) && !value.length);
}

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

/** For `ui.visibleWhen`; a boolean may also be listed as `'1'` or `'0'`. */
const matchesVisible: Matches = (value, listed) => listed === comparable(value) || (typeof value === 'boolean' && listed === (value ? '1' : '0'));

/** As Laravel's `required_if`: a boolean is only `'true'` or `'false'`, numbers match by value. */
const matchesRequired: Matches = (value, listed) => {
  const own = comparable(value);

  if (own === listed) return true;
  if (own === null || listed === null || !NUMERIC.test(own) || !NUMERIC.test(listed)) return false;

  // PHP compares integers beyond this exactly.
  return Number(own) === Number(listed) && Math.abs(Number(own)) <= Number.MAX_SAFE_INTEGER;
};

/** An empty field holds '' or [] here but may be sent as null. */
const matchesUnless: Matches = (value, listed) =>
  (listed === null && (value === '' || (Array.isArray(value) && !value.length))) || matchesRequired(value, listed);

/** A field missing from `values` (hidden, or not in the form) counts as absent. */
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

/** What only the server can decide is left to it. */
export function isRequired(descriptor: FieldDescriptor, mode: FormMode, values: Record<string, unknown> = {}): boolean {
  if (descriptor.required?.[mode]) return true;

  return (descriptor.requiredWhen?.[mode] ?? []).some(
    // An absent value may be sent as it is, as null or not at all, which `required_if` tells apart.
    (condition) =>
      !(condition.rule === 'if' && isAbsent(values[condition.fields[0]])) &&
      conditionHolds(condition, values, condition.rule === 'unless' ? matchesUnless : matchesRequired)
  );
}
