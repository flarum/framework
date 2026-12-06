import app from 'flarum/admin/app';
import extractText from 'flarum/common/utils/extractText';
import type { ModelIssue } from './models';

export const CONNECTIONS_SETTING = 'flarum-ai.connections';
export const DEFAULT_SETTING = 'flarum-ai.default_connection';
export const FEATURES_SETTING = 'flarum-ai.features';
export const MEMBER_DAILY_SETTING = 'flarum-ai.member_daily_tokens';
export const GUEST_DAILY_SETTING = 'flarum-ai.guest_daily_tokens';

/**
 * A connection as the admin page holds it. The server never sends a key, only
 * whether one is saved. A `key` is set here only between the admin typing a
 * new one (or `''` to remove it) and saving.
 */
export interface Connection {
  driver: string;
  url?: string;
  /** For providers reached by region, such as Bedrock. */
  region?: string;
  /** A Bedrock connection's guardrail ID or ARN, and the version it uses. */
  guardrail_id?: string;
  guardrail_version?: string;
  model?: string;
  monthly_tokens?: number;
  include_stream_usage?: boolean;
  hasKey?: boolean;
  key?: string;
}

export type Connections = Record<string, Connection>;

export interface FeatureInfo {
  key: string;
  /** A translation key. */
  label: string;
  /** A translation key. */
  description: string | null;
  /** The ID of the extension that registered it. */
  extension: string | null;
  /** Null when only the forum itself uses the feature. */
  permission: string | null;
  /** Whether only the forum itself uses the feature, so members and guests are never given it. */
  system: boolean;
}

export interface FeatureSettings {
  enabled?: boolean;
  connection?: string;
  model?: string;
  daily_tokens?: number;
  temperature?: number;
  max_tokens?: number;
}

export interface AiPayload {
  connectionsWithKeys: string[];
  drivers: string[];
  keyOptional: string[];
  urlRequired: string[];
  regionRequired: string[];
  /** Whether the AWS SDK Bedrock needs is installed. */
  awsSdk: boolean;
  /** Models a feature's temperature is left out for, as they refuse one. */
  temperatureIgnored: { feature: string; connection: string; model: string }[];
  /** The model each connection uses when a feature names none. */
  defaultModels: Record<string, string>;
  lockedConnections: Connections;
  lockedDefault: string | null;
  features: FeatureInfo[];
  /** The models features use that are deprecated or gone. */
  modelIssues: ModelIssue[];
  /** The address each provider is reached at when a connection gives none. */
  defaultUrls: Record<string, string>;
  /** Tokens each connection has used this calendar month. */
  monthlyUsage: Record<string, number>;
  /** When the scheduler last ran, if it ever has. */
  schedulerLastRun: string | null;
  /** The checks the server makes on save, so forms can make them first. */
  rules: { namePattern: string; modelMaxLength: number; regionPattern: string; guardrailPattern: string; guardrailVersionPattern: string };
}

/**
 * Where to get an API key for each provider that needs one.
 */
export const KEY_URLS: Record<string, string> = {
  anthropic: 'https://platform.claude.com/settings/keys',
  bedrock: 'https://docs.aws.amazon.com/bedrock/latest/userguide/api-keys.html',
  deepseek: 'https://platform.deepseek.com/api_keys',
  gemini: 'https://aistudio.google.com/app/apikey',
  groq: 'https://console.groq.com/keys',
  mistral: 'https://console.mistral.ai/api-keys',
  openai: 'https://platform.openai.com/api-keys',
  openrouter: 'https://openrouter.ai/settings/keys',
  xai: 'https://console.x.ai/',
};

export function aiPayload(): AiPayload {
  return (app.data as unknown as Record<string, AiPayload>)['flarum-ai'];
}

export function parseObject<T>(json: string | undefined): Record<string, T> {
  try {
    const value = JSON.parse(json || '{}');

    return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
  } catch {
    return {};
  }
}

/**
 * The stored connections, each told whether it has a saved key.
 */
export function parseConnections(json: string | undefined, withKeys: string[] = aiPayload().connectionsWithKeys): Connections {
  const connections = parseObject<Connection>(json);

  Object.keys(connections).forEach((name) => (connections[name] = { ...connections[name], hasKey: withKeys.includes(name) }));

  return connections;
}

/**
 * What's sent to the server. A connection without a `key` keeps the one saved
 * for it, if its provider and API URL haven't changed.
 */
export function serializeConnections(connections: Connections): string {
  return JSON.stringify(Object.fromEntries(Object.entries(connections).map(([name, { hasKey, ...connection }]) => [name, connection])));
}

/**
 * What the page keeps once saved: whether each connection has a key, never
 * the key itself.
 */
export function withoutKeys(connections: Connections): Connections {
  return Object.fromEntries(
    Object.entries(connections).map(([name, { key, hasKey, ...connection }]) => [
      name,
      { ...connection, hasKey: key === undefined ? !!hasKey : key !== '' },
    ])
  );
}

/**
 * Settings as stored, without the page's `hasKey` flags, for comparing with
 * what the server sent.
 */
export function storedForm(connections: Connections): string {
  return serializeConnections(withoutKeys(connections));
}

/**
 * A token limit typed into a field: a whole number above zero, nothing for no
 * limit, or `false` when it's neither.
 */
export function parseTokens(value: string | number | undefined | null): number | null | false {
  const text = String(value ?? '').trim();

  if (text === '') return null;

  const tokens = Number(text);

  return /^\d+$/.test(text) && Number.isInteger(tokens) && tokens > 0 ? tokens : false;
}

/**
 * A temperature typed into a field: a number from 0 to 2, nothing for the
 * extension's own, or `false` when it's neither.
 */
export function parseTemperature(value: string | number | undefined | null): number | null | false {
  const text = String(value ?? '').trim();

  if (text === '') return null;

  const temperature = Number(text);

  return /^\d*\.?\d+$/.test(text) && temperature >= 0 && temperature <= 2 ? temperature : false;
}

export function nameIsValid(name: string): boolean {
  return new RegExp(aiPayload().rules.namePattern, 'i').test(name);
}

export function driverLabel(driver: string): string {
  const key = `flarum-ai.admin.drivers.${driver}`;
  const label = extractText(app.translator.trans(key));

  // Providers set up in config.php can be ones the admin page doesn't offer.
  return label === key ? driver : label;
}

export function formatTokens(tokens: number): string {
  return new Intl.NumberFormat(app.translator.getLocale() || undefined).format(tokens);
}
