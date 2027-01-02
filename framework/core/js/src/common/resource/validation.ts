import app from '../app';
import fireDebugWarning from '../helpers/fireDebugWarning';
import { constraintsFor, isAbsent, isRequired } from './constraints';
import type { FieldConstraints, FieldDescriptor, FormMode } from './types';

const EMAIL = /^[^\s@]+@[^\s@]+$/;
const URL_SHAPE = /^[a-z][a-z\d+.-]*:\/\/[^\s/?#]+/i;
/** What `new URL()` rejects but Laravel's `url` rule may accept, e.g. the host `999.1.1.1`. */
const LOOSE_URL = /^[a-z][a-z\d+.-]*:\/\/[^\s/?#]+(?:[/?#]\S*)?$/i;
const UUID = /^[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}$/i;
/** As Laravel's `Str::isUlid()`. */
const ULID = /^[0-7][0-9a-hjkmnp-tv-z]{25}$/i;
/** Leading zeros are let through, the server decides on those. */
const IPV4 = /^(?:(?:25[0-5]|2[0-4]\d|1?\d?\d|0+\d{1,3})\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d|0+\d{1,3})$/;
const HEX_COLOR = /^#(?:[0-9a-f]{3}){1,2}$|^#(?:[0-9a-f]{4}){1,2}$/i;
const INTEGER = /^\s*[+-]?\d+\s*$/;
const ACCEPTED: unknown[] = [true, 'yes', 'on', 1, '1', 'true'];
const DECLINED: unknown[] = [false, 'no', 'off', 0, '0', 'false'];

/** Null when JS cannot compile the pattern. */
const patterns = new Map<string, RegExp | null>();

/** Rejects `ResourceFormState.save()` before the request. */
export class ValidationError extends Error {
  constructor(public readonly errors: Record<string, string[]>) {
    super('The form has invalid fields.');
    this.name = 'ValidationError';
  }
}

function ruleMessage(constraints: FieldConstraints, rule: string, key: string, params: Record<string, unknown> = {}): string {
  return constraints.messages?.[rule] ?? app.translator.trans(`core.lib.resource.validation.${key}`, params, true);
}

/** In unicode mode, which PCRE's `\p{L}` and the like need. */
function pattern(field: FieldDescriptor, source: string, flags: string): RegExp | null {
  const all = new Set(flags);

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

const FORMATS: Record<string, { message: string; holds: (value: string) => boolean }> = {
  email: { message: 'email', holds: (value) => EMAIL.test(value) },
  uri: { message: 'url', holds: isUrl },
  uuid: { message: 'uuid', holds: (value) => UUID.test(value) },
  ulid: { message: 'ulid', holds: (value) => ULID.test(value) },
  ip: { message: 'ip', holds: (value) => IPV4.test(value) || isIpv6(value) },
  ipv4: { message: 'ipv4', holds: (value) => IPV4.test(value) },
  ipv6: { message: 'ipv6', holds: isIpv6 },
  'hex-color': { message: 'hex_color', holds: (value) => HEX_COLOR.test(value) },
};

/** Tolerates float error (`0.3` of `0.1`). */
function isMultipleOf(value: number, step: number): boolean {
  const ratio = value / step;

  return Math.abs(ratio - Math.round(ratio)) <= 1e-9 * Math.max(1, Math.abs(ratio));
}

/** A number field's text is sent as a number, so `1e3` and `2.0` are whole there. */
function isInteger(field: FieldDescriptor, value: string | number): boolean {
  return field.kind === 'string' ? INTEGER.test(String(value)) : Number.isInteger(Number(value));
}

/** `1.0` is a listed `1`, as for the server. */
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
  /** The form's values by field name, for `requiredWhen`. */
  values?: Record<string, unknown>;
  /** Whether the value is sent, for `filled`. Default true. */
  sent?: boolean;
}

/** The messages for `value`. Callers skip `conditional` fields. */
export function validateValue(field: FieldDescriptor, value: unknown, mode: FormMode, options: ValidateOptions = {}): string[] {
  const constraints = constraintsFor(field, mode);

  if (isAbsent(value)) {
    if (isRequired(field, mode, options.values)) return [ruleMessage(constraints, 'required', 'required')];

    return constraints.filled && options.sent !== false ? [ruleMessage(constraints, 'filled', 'required')] : [];
  }

  const errors: string[] = [];
  const fail = (rule: string, key: string, params?: Record<string, unknown>) => errors.push(ruleMessage(constraints, rule, key, params));

  if (constraints.accepted && !ACCEPTED.includes(value)) fail('accepted', 'accepted');
  if (constraints.declined && !DECLINED.includes(value)) fail('declined', 'declined');

  if (typeof value === 'string') {
    const { minLength, maxLength, format } = constraints;
    const length = [...value].length;

    if (minLength !== undefined && length < minLength) fail('minLength', 'min_length', { count: minLength });
    if (maxLength !== undefined && length > maxLength) fail('maxLength', 'max_length', { count: maxLength });
    if (patternErrors(field, constraints, value)) fail('pattern', 'pattern');
    if (format !== undefined && FORMATS[format]?.holds(value) === false) fail('format', FORMATS[format].message);
  }

  if (typeof value === 'string' || typeof value === 'number') {
    const { minimum, maximum, exclusiveMinimum, exclusiveMaximum, multipleOf } = constraints;
    const number = Number(value);

    if (constraints.enum && !isListed(field, value, constraints.enum)) fail('enum', 'enum');
    if (constraints.integer && !isInteger(field, value)) fail('integer', 'integer');

    if (Number.isFinite(number)) {
      if (minimum !== undefined && number < minimum) fail('minimum', 'minimum', { min: minimum });
      if (maximum !== undefined && number > maximum) fail('maximum', 'maximum', { max: maximum });
      if (exclusiveMinimum !== undefined && number <= exclusiveMinimum) fail('exclusiveMinimum', 'exclusive_minimum', { min: exclusiveMinimum });
      if (exclusiveMaximum !== undefined && number >= exclusiveMaximum) fail('exclusiveMaximum', 'exclusive_maximum', { max: exclusiveMaximum });
      if (multipleOf && !isMultipleOf(number, multipleOf)) fail('multipleOf', 'multiple_of', { value: multipleOf });
    }
  }

  if (Array.isArray(value)) {
    const { minItems, maxItems, items } = constraints;
    const allowed = items?.enum;

    if (minItems !== undefined && value.length < minItems) fail('minItems', 'min_items', { count: minItems });
    if (maxItems !== undefined && value.length > maxItems) fail('maxItems', 'max_items', { count: maxItems });

    if (allowed && value.some((item) => (typeof item === 'string' || typeof item === 'number') && !allowed.includes(String(item)))) {
      fail('items', 'items_enum');
    }
  }

  return errors;
}
