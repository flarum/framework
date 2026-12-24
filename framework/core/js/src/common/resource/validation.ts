import app from '../app';
import fireDebugWarning from '../helpers/fireDebugWarning';
import { constraintsFor, isAbsent, isRequired } from './constraints';
import type { FieldConstraints, FieldDescriptor, FormMode } from './types';

const EMAIL = /^[^\s@]+@[^\s@]+$/;
const URL_SHAPE = /^[a-z][a-z\d+.-]*:\/\/[^\s/?#]+/i;
/** For what `new URL()` rejects but Laravel's `url` rule may accept, e.g. a host like `999.1.1.1`. */
const LOOSE_URL = /^[a-z][a-z\d+.-]*:\/\/[^\s/?#]+(?:[/?#]\S*)?$/i;
const UUID = /^[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}$/i;
/** As Laravel's `Str::isUlid()`: 26 Crockford base32 characters, the first at most 7. */
const ULID = /^[0-7][0-9a-hjkmnp-tv-z]{25}$/i;
/** Leading zeros are let through, the server decides on those. */
const IPV4 = /^(?:(?:25[0-5]|2[0-4]\d|1?\d?\d|0+\d{1,3})\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d|0+\d{1,3})$/;
const HEX_COLOR = /^#(?:[0-9a-f]{3}){1,2}$|^#(?:[0-9a-f]{4}){1,2}$/i;
const INTEGER = /^\s*[+-]?\d+\s*$/;
const ACCEPTED: unknown[] = [true, 'yes', 'on', 1, '1', 'true'];
const DECLINED: unknown[] = [false, 'no', 'off', 0, '0', 'false'];

/** Compiled patterns by source and flags; null when JS cannot compile it. */
const patterns = new Map<string, RegExp | null>();

/**
 * Rejected by `ResourceFormState.save()` when client-side validation fails; no request was sent.
 */
export class ValidationError extends Error {
  constructor(public readonly errors: Record<string, string[]>) {
    super('The form has invalid fields.');
    this.name = 'ValidationError';
  }
}

/**
 * The server's custom message for a constraint (`constraints.messages[rule]`) when it sent one, else the
 * generic translation `core.lib.resource.validation.{key}`.
 */
function ruleMessage(constraints: FieldConstraints, rule: string, key: string, params: Record<string, unknown> = {}): string {
  return constraints.messages?.[rule] ?? app.translator.trans(`core.lib.resource.validation.${key}`, params, true);
}

/**
 * Compile a server pattern, always in unicode mode (PCRE's `\p{L}` and the like need it). A pattern
 * JS cannot compile is skipped, with one debug warning.
 */
function pattern(field: FieldDescriptor, source: string, flags: string = ''): RegExp | null {
  const all = new Set(flags.split(''));

  if (!all.has('v')) all.add('u');

  const normalized = [...all].sort().join('');
  const key = `${normalized}/${source}`;

  if (!patterns.has(key)) {
    let compiled: RegExp | null = null;

    try {
      compiled = new RegExp(source, normalized);
    } catch (error) {
      fireDebugWarning(`Resource field [${field.name}]: its pattern cannot be compiled in JavaScript and is not checked client-side.`, error);
    }

    patterns.set(key, compiled);
  }

  return patterns.get(key)!;
}

function isUrl(value: string): boolean {
  if (!URL_SHAPE.test(value)) return false;

  try {
    new URL(value);

    return true;
  } catch {
    return LOOSE_URL.test(value);
  }
}

function isIpv6(value: string): boolean {
  if (!/^[\da-f:.]+$/i.test(value) || !value.includes(':')) return false;

  try {
    new URL(`http://[${value}]/`);

    return true;
  } catch {
    return false;
  }
}

/** Whether the format holds; unknown formats hold. */
function formatHolds(format: string, value: string): boolean {
  switch (format) {
    case 'email':
      return EMAIL.test(value);
    case 'uri':
      return isUrl(value);
    case 'uuid':
      return UUID.test(value);
    case 'ulid':
      return ULID.test(value);
    case 'ipv4':
      return IPV4.test(value);
    case 'ipv6':
      return isIpv6(value);
    case 'ip':
      return IPV4.test(value) || isIpv6(value);
    case 'hex-color':
      return HEX_COLOR.test(value);
    default:
      return true;
  }
}

/** The translation key of a format's message. */
const FORMAT_MESSAGES: Record<string, string> = {
  email: 'email',
  uri: 'url',
  uuid: 'uuid',
  ulid: 'ulid',
  ip: 'ip',
  ipv4: 'ipv4',
  ipv6: 'ipv6',
  'hex-color': 'hex_color',
};

/** Whether `value` is a multiple of `step`, tolerating float error (`0.3` of `0.1`). */
function isMultipleOf(value: number, step: number): boolean {
  const ratio = value / step;

  return Math.abs(ratio - Math.round(ratio)) <= 1e-9 * Math.max(1, Math.abs(ratio));
}

/** A number field's text is sent as a number, so `1e3` and `2.0` are whole there. */
function isInteger(field: FieldDescriptor, value: string | number): boolean {
  return field.kind === 'string' ? INTEGER.test(String(value)) : Number.isInteger(Number(value));
}

/** Compared by value for a number field, whose text is sent as a number: `1.0` is a listed `1`. */
function isListed(field: FieldDescriptor, value: string | number, listed: string[]): boolean {
  if (field.kind !== 'integer' && field.kind !== 'number') return listed.includes(String(value));

  return listed.some((item) => Number(item) === Number(value));
}

function patternErrors(field: FieldDescriptor, constraints: FieldConstraints, value: string): boolean {
  const list = [
    ...(constraints.pattern !== undefined ? [{ pattern: constraints.pattern, flags: constraints.patternFlags }] : []),
    ...(constraints.patterns ?? []),
  ];

  return list.some((entry) => {
    const regex = pattern(field, entry.pattern, entry.flags ?? '');

    return !!regex && !regex.test(value);
  });
}

export interface ValidateOptions {
  /** The form's current values by field name, for `requiredWhen`. Default: none. */
  values?: Record<string, unknown>;
  /** Whether the value is sent, for the `filled` constraint. Default true. */
  sent?: boolean;
}

/**
 * The translated messages for `value` against the field in `mode`, none when valid. Uniqueness,
 * `present`, `requiredConditional` and other server-only rules are left to the server; so are a
 * pattern JS cannot compile and an unknown format. Callers skip `conditional` fields.
 */
export function validateValue(field: FieldDescriptor, value: unknown, mode: FormMode, options: ValidateOptions = {}): string[] {
  const constraints = constraintsFor(field, mode);

  if (isAbsent(value)) {
    if (isRequired(field, mode, options.values)) return [ruleMessage(constraints, 'required', 'required')];

    return constraints.filled && options.sent !== false ? [ruleMessage(constraints, 'filled', 'required')] : [];
  }

  const errors: string[] = [];
  const scalar = typeof value === 'string' || typeof value === 'number';

  if (constraints.accepted && !ACCEPTED.includes(value)) errors.push(ruleMessage(constraints, 'accepted', 'accepted'));
  if (constraints.declined && !DECLINED.includes(value)) errors.push(ruleMessage(constraints, 'declined', 'declined'));

  if (typeof value === 'string') {
    const length = [...value].length;

    if (constraints.minLength !== undefined && length < constraints.minLength) {
      errors.push(ruleMessage(constraints, 'minLength', 'min_length', { count: constraints.minLength }));
    }
    if (constraints.maxLength !== undefined && length > constraints.maxLength) {
      errors.push(ruleMessage(constraints, 'maxLength', 'max_length', { count: constraints.maxLength }));
    }
    if (patternErrors(field, constraints, value)) errors.push(ruleMessage(constraints, 'pattern', 'pattern'));

    if (constraints.format !== undefined && !formatHolds(constraints.format, value)) {
      errors.push(ruleMessage(constraints, 'format', FORMAT_MESSAGES[constraints.format]));
    }
  }

  if (constraints.enum && scalar && !isListed(field, value, constraints.enum)) errors.push(ruleMessage(constraints, 'enum', 'enum'));

  if (constraints.integer && scalar && !isInteger(field, value)) {
    errors.push(ruleMessage(constraints, 'integer', 'integer'));
  }

  if (scalar) {
    const number = Number(value);

    if (Number.isFinite(number)) {
      if (constraints.minimum !== undefined && number < constraints.minimum) {
        errors.push(ruleMessage(constraints, 'minimum', 'minimum', { min: constraints.minimum }));
      }
      if (constraints.maximum !== undefined && number > constraints.maximum) {
        errors.push(ruleMessage(constraints, 'maximum', 'maximum', { max: constraints.maximum }));
      }
      if (constraints.exclusiveMinimum !== undefined && number <= constraints.exclusiveMinimum) {
        errors.push(ruleMessage(constraints, 'exclusiveMinimum', 'exclusive_minimum', { min: constraints.exclusiveMinimum }));
      }
      if (constraints.exclusiveMaximum !== undefined && number >= constraints.exclusiveMaximum) {
        errors.push(ruleMessage(constraints, 'exclusiveMaximum', 'exclusive_maximum', { max: constraints.exclusiveMaximum }));
      }
      if (constraints.multipleOf && !isMultipleOf(number, constraints.multipleOf)) {
        errors.push(ruleMessage(constraints, 'multipleOf', 'multiple_of', { value: constraints.multipleOf }));
      }
    }
  }

  if (Array.isArray(value)) {
    if (constraints.minItems !== undefined && value.length < constraints.minItems) {
      errors.push(ruleMessage(constraints, 'minItems', 'min_items', { count: constraints.minItems }));
    }
    if (constraints.maxItems !== undefined && value.length > constraints.maxItems) {
      errors.push(ruleMessage(constraints, 'maxItems', 'max_items', { count: constraints.maxItems }));
    }

    const allowed = constraints.items?.enum;

    if (allowed && value.some((item) => (typeof item === 'string' || typeof item === 'number') && !allowed.includes(String(item)))) {
      errors.push(ruleMessage(constraints, 'items', 'items_enum'));
    }
  }

  return errors;
}
